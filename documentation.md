# Motoka · Contrat HTTP pour le web et le mobile

État du 21 décembre 2026 · Laravel `backEvoluer` · Expo `adminAgence` · étape 26, rentabilité.

Ce document accompagne les deux dépôts. La référence de maintenance est `documentation.md` côté Laravel. Sa copie mobile est `src/documentation.md`. Les chemins ci-dessous sont relatifs à `/api`, sauf dans [l’inventaire complet](#routes). Les valeurs et identifiants sont fictifs. Les réponses montrées sont des extraits.

[Session](#session) · [Accès](#acces) · [Administration](#administration) · [Flotte](#flotte) · [Transport](#transport) · [Colis](#colis) · [Caisse et paie](#finance) · [Support](#support) · [Notifications](#notifications) · [Recette](#recette) · [Routes](#routes)

<a id="session"></a>
## 1. Connexion et conventions HTTP

En local, utiliser `http://127.0.0.1:8000/api` depuis le poste de développement. Pour un navigateur servi depuis une autre origine, vérifier la requête préliminaire CORS, l’origine autorisée et les en-têtes `Authorization` et `Content-Type`. Utiliser HTTPS hors développement. Ne jamais inclure le jeton dans une URL ou des traces.

1. Vérifier `GET /test`. La réponse contient `status: "success"`.
2. Envoyer `POST /login` avec `Accept: application/json` et `Content-Type: application/json`.

```json
{"email":"responsable@example.org","password":"MOT_DE_PASSE_DE_TEST"}
```

```json
{"user":{"id":17,"role_enum":"adminSuccursale","Idagence":2,"Idsuccursale":8},"token":"JETON_DE_TEST","role":"adminSuccursale"}
```

3. Ajouter `Authorization: Bearer JETON_DE_TEST` aux appels protégés. Au rechargement, `GET /me` retourne directement le compte, avec ses relations selon le rôle. Lire `role_enum`, `Idagence` et `Idsuccursale`. Un compte chauffeur peut ne pas encore avoir de profil.
4. `PUT /user/change-password` reçoit `current_password`, `new_password` et `new_password_confirmation`. `POST /logout` termine la session. Vider le cache de l’ancien utilisateur, y compris lors d’un changement de jeton.
5. L’inscription publique exige désormais la vérification de l’adresse du premier administrateur. Les anciens clients doivent demander un code avant la création.

#### Création autonome d’une agence

- Envoyer `POST /register-agence/code` avec `{"admin_email":"direction@example.org"}`. Le serveur envoie un code à six chiffres à cette adresse et renvoie `plan` avec le nom, les quotas, la devise et les prix mensuel et annuel de Starter. Attendre 60 secondes avant de demander un nouvel envoi.
- Envoyer `POST /register-agence` avec `agence_nom`, `agence_email`, `agence_telephone`, `admin_name`, `admin_email`, `admin_password` (8 à 72 caractères) et `code`. Les champs `agence_adresse` et `agence_slug` sont facultatifs. Limites de 50 caractères pour le nom, l’adresse physique et l’e-mail de l’agence et de 20 pour les téléphones.
- Le code expire après 10 minutes ou cinq erreurs. Un nouvel envoi invalide le code précédent. Un échec de validation renvoie 422, une limitation de fréquence renvoie 429.
- La réponse 201 contient `agence`, `admin` et `token`. Le mobile ouvre la session avec `admin` et conserve le jeton dans le stockage sécurisé. Le serveur impose le rôle `adminAgence` et le plan Starter. Aucun paiement n’est effectué.

### Réponses à normaliser

| Famille | Extraction côté client, après décodage JSON |
|---|---|
| Agences, succursales, utilisateurs, support | Liste dans `body.data` et pagination au premier niveau |
| Chauffeurs administrés, courses, colis | Liste dans `body.data.data` et pagination dans `body.data` |
| Véhicules | `body.data` et pagination `body.meta` de Laravel Resource |
| Itinéraires, passagers, journaux financiers | Envoyer `page=1` pour obtenir une page sous `body.data`. Sans `page`, la liste peut être un tableau sous `data` |
| Détail | Selon la ressource, objet direct ou `body.data`. Les écritures de comptes et agences peuvent renvoyer `body.user` ou `body.agence` |
| Réponses 204 | Aucun corps à décoder, notamment lors d’une réponse à un ticket |

Lire `current_page`, `last_page`, `per_page` et `total`. Une recherche ou un changement de filtre repart de la page 1. Les montants décimaux peuvent être des chaînes, par exemple `"2000.00"`. Convertir avant un calcul. Les dates civiles utilisent `YYYY-MM-DD`. Les instants utilisent une date ISO avec fuseau. Distinguer zéro, valeur absente et champ explicitement nul.

| HTTP | Réaction attendue |
|---|---|
| 200 / 201 / 204 | Actualiser l’objet et les listes concernées |
| 401 | Sur appel protégé, invalider la session expirée ou révoquée |
| 403 | Afficher la raison, notamment rôle, périmètre, compte ou quota |
| 404 | Ressource absente ou masquée par le périmètre |
| 409 | Relire l’état, le montant ou la révision avant de demander une nouvelle confirmation |
| 422 | Associer `errors` aux champs. Sinon afficher `message` ou `error` |
| 429 / 5xx / coupure | Temporiser et vérifier si l’opération existe avant de la répéter. Éviter d’afficher les détails techniques du serveur |

<a id="acces"></a>
## 2. Permissions et identifiants

| Rôle de connexion | Périmètre et écrans à proposer |
|---|---|
| `superAdmin` | Administration des agences, plans, renouvellements et opérations interagences. File technique Motoka uniquement pour le support |
| `adminAgence` | Personnel, succursales, parc, transport, caisse, paie, support interne et demandes techniques de son agence |
| `adminSuccursale` | Gestion opérationnelle locale, personnel local, parc, paie et caisse. Fiche de succursale en lecture seule. Aucun ajout de responsable. Accès aux deux niveaux de support dans sa succursale |
| `dispatcher` | Consultation du parc, des lignes et des courses, opérations de réservation et d’expédition selon périmètre. Tickets internes personnels |
| `chauffeur` | Dossier personnel, courses affectées, signalements, création de dépenses de service, salaires payés et tickets internes personnels |

Le serveur contrôle les autorisations. Pour reproduire les menus du mobile, consulter `src/navigation/access.ts`. Certaines actions d’exploitation sont plus restreintes dans les menus que dans les routes génériques. Ne pas construire un menu à partir de la seule présence d’une route.

| Identifiant | Usage |
|---|---|
| `user.id` | Compte, `Idmanager`, `responsable_id` et **tous** les chemins `/admin/chauffeurs/{id}` |
| `user.chauffeur.Idchauffeur` | Profil métier à affecter à une course ou comme propriétaire de véhicule |
| `Idagence`, `Idsuccursale` | Agence et succursale d’origine. `Idsuccursale_arrivee` est la destination de la course |
| `Idvehicule` | Identifiant brut. Les ressources du parc exposent aussi `id`, `agence_id` et `succursale_id` |
| `Idcource` | Orthographe du champ course utilisée pour billets, colis et navigation. Exception pour l’action véhicule `assigner` qui lit `Idcourse` |
| `Iditinerary`, `Idclient`, `Idpassager`, `Idcolis` | Ligne, client, voyageur et colis |
| `IdSalaireChauffeur`, `IdTicketSupp` | Clés des fiches de paie et tickets de support |

<a id="administration"></a>
### Signalement et dépenses après une coupure réseau

Pour `POST /courses/{id}/signaler`, les étapes `depart` et `arrivee` acceptent ensemble `reference_mobile` (64 caractères maximum) et `signale_le` (UTC ISO 8601 avec millisecondes, par exemple `2026-12-22T08:35:00.000Z`). Sans ces deux champs, l’heure du serveur reste utilisée. Le serveur vérifie l’affectation et l’état de la course. Un signalement ne peut pas précéder la création de la course ou, pour une arrivée, la confirmation du départ. Le délai maximal est de sept jours et la tolérance d’horloge future de deux minutes.

Conserver la même référence et le même instant lors des nouvelles tentatives. Une répétition identique retourne la confirmation existante sans nouvelle notification. Un signalement concurrent incompatible reçoit 409. Les dépenses reprennent la même `reference_saisie` et les mêmes champs sur `POST /depenses`. Les paiements, le contrôle des billets et les retraits restent en ligne.

## 3. Agences, abonnements, succursales et comptes

### Fiches et historiques paginés

Les appels ci-dessous utilisent GET. Envoyer `taille=5` pour un aperçu ou `taille=20&page=1` pour la liste complète. Lire `data`, `total`, `current_page` et `last_page` au premier niveau. Charger la suite tant que `current_page < last_page`. Les appels historiques sans les nouveaux paramètres conservent leur format.

| Fiche | Paramètres |
|---|---|
| `/succursales/{id}` | `rubrique=apercu` renvoie la fiche et les totaux sans listes. Les rubriques paginées sont `courses`, `personnel`, `vehicules`, `colis`, `recettes` et `depenses`. |
| `/agences/{id}` | `rubrique=apercu` allège la fiche. `rubrique=administrateurs` ou `rubrique=courses` renvoie une page. Accès plateforme uniquement. |
| `/agences/{id}/abonnement` | `rubrique=historique` donne accès aux opérations au-delà des 20 dernières. Accès interdit à l’administrateur de succursale. |
| `/admin/chauffeurs/{id}/courses` | Envoyer `taille`. L’identifiant désigne le compte utilisateur. |
| `/vehicules/{id}` | `rubrique=courses` renvoie les trajets du véhicule. |
| `/vehicules/{id}/maintenances` | Envoyer `taille`. Le champ `cout_total` couvre toutes les pages. |
| `/admin/chauffeurs/{id}/salaires` et `/chauffeur/salaires` | Envoyer `taille`. Filtres facultatifs `etat=paid` ou `pending` et `periode=AAAA-MM`. Le chauffeur voit seulement ses versements effectués. |

Sur la fiche succursale, choisir `sens=depart` ou `sens=arrivee` pour les courses et les colis. Les arrivées de courses incluent tous les statuts à destination de cette succursale. Les colis reçus nécessitent une réception enregistrée. Pour le personnel, `groupe=chauffeurs` ou `groupe=equipe` distingue les chauffeurs des autres membres. Les montants de `finances` sont ventilés par devise, toutes périodes confondues, hors annulations.

Toutes les listes de courses acceptent `q` (nom, adresse ou numéro), `statut` (`en_attente`, `en_cours`, `termine`, `annulee`), `debut` et `fin` au format AAAA-MM-JJ. Les deux dates sont incluses. La période porte sur le départ prévu ou, à défaut, la création. Le tri suit les numéros de course décroissants.


**Agences.** `GET /agences?page=1&q=...`, `GET /agences/{id}`, `POST /agences`, `PUT /agences/{id}` et `DELETE /agences/{id}` sont réservés à la plateforme. Fournir `nom`, `email`, `telephone`. Formules `starter`, `business`, `enterprise`. Statuts `actif`, `suspendu`, `ferme`. `PUT /agences/{id}/toggle-status` bascule l’état. Pour imposer un état connu, le mobile envoie `statut_enum` via la modification de l’agence. `GET /agence` et `PUT /agence/settings` concernent l’agence courante.

**Abonnements.** `GET /abonnements` renvoie les plans. `GET /agences/{id}/abonnement` renvoie `agence`, `plan`, `expiration`, `expire`, `usage` et `historique`. Les quotas utilisateurs, véhicules et succursales sont partagés par toute l’agence. L’historique est masqué au responsable de succursale. La plateforme peut modifier `prix_mensuel`, `prix_annuel`, `max_utilisateurs`, `max_vehicules` et `max_succursales` via `PUT /abonnements/{id}`, changer la formule via `PUT /agences/{id}/update-plan` avec `plan_enum` et renouveler via `POST /agences/{id}/renouveler`. Reprendre exactement la formule, le tarif et l’expiration lus dans le résumé, y compris `null` si l’expiration est absente.

```json
{"periode":"mensuel","plan":"business","tarif":50,"expiration":null}
```

`periode` accepte `mensuel` ou `annuel`. Un conflit 409 impose de relire le résumé.

**Succursales.** `POST /succursales` reçoit `nom`, `ville`, `adresse`, `telephone`, éventuellement `Idmanager` et le périmètre `Idagence`. L’agence ne se modifie pas sur une fiche existante. Pour choisir un responsable actif disponible, interroger `GET /succursales/responsables?Idagence=2&Idsuccursale=8`. La réponse est un tableau de comptes. Omettre la succursale à la création. `Idmanager: null` permet de retirer le responsable sur la fiche.

**Comptes.** `GET /admin/users` admet `page`, `q`, `role_enum`, `est_actif`, `Idagence` et `Idsuccursale`. Pour créer, utiliser le chemin du rôle sous `/admin/users/` — `admin-agence`, `admin-succursale` ou `dispatcher`. Pour désigner le responsable dès la création, inclure `responsable` dans le corps de `POST /admin/users/admin-succursale`. La liste et la fiche renvoient `succursale.Idmanager` si le compte est rattaché à une succursale. Si cet identifiant correspond à `id`, retirer la responsabilité depuis la succursale avant tout changement de rôle, réaffectation, désactivation ou suppression.

```json
{"name":"Amina","email":"amina@example.org","telephone":"0990000001","password":"SECRET_DE_TEST","password_confirmation":"SECRET_DE_TEST","Idagence":2,"Idsuccursale":8,"responsable":true}
```

Un seul responsable désigné par succursale. `responsable: false` crée un administrateur supplémentaire. En cas de conflit, la création est annulée. `PUT /admin/users/{id}/toggle-status` accepte `est_actif`. Retirer une affectation de responsable avant de déplacer ou désactiver le compte concerné.

<a id="flotte"></a>
## 4. Chauffeurs, véhicules et entretiens

1. Créer le compte via `POST /admin/chauffeurs` avec les champs d’identité et de mot de passe de l’exemple précédent, sans `responsable`. Conserver `user.id`.
2. Compléter le profil via `PUT /admin/chauffeurs/{id}`. Le chauffeur peut aussi utiliser `GET /chauffeur/profile`, `POST /chauffeur/complete-profile` et `PUT /chauffeur/profile`. Les conditions de rémunération relèvent de l’administration.

```json
{"numeroPermis":"ABC123","DateValidite":"2099-12-31","type_contrat":"salarie","salaireBase":100000,"commission":10}
```

Permis de 5 à 20 lettres majuscules ou chiffres et date future. Contrats `salarie` ou `adherent`. Le passage au contrat `adherent` déclenche une recette en USD, avec `frais_adhesion` de 50 par défaut. Confirmer le montant et le mode de paiement avant ce changement. États `statut_Enum` — `dispo`, `en_course`, `conge`, `suspendu`. Le statut `en_course` dépend de la course active. La liste accepte aussi `statut=incomplet`. Les gains `revenu` et `NbreCourse` sont calculés sur les courses terminées. `NoteMoyenne` est la moyenne globale recalculée à chaque évaluation. Zéro indique une absence de notes.

#### Performance des chauffeurs

Ces routes utilisent l’identifiant du compte chauffeur. Accès réservé aux administrateurs. Un administrateur de succursale voit les chauffeurs rattachés à sa succursale et les courses qui en partent ou y arrivent. Les statistiques de cet écran suivent ce périmètre et peuvent différer de la moyenne globale du profil.

- `GET /admin/chauffeurs/{id}/performance?filtre=toutes&page=1` renvoie `stats` (total, notes, moyenne nullable, mesures, ponctuels), `semaines`, `classement`, `perimetre` et `historique` paginé par cinq. Le filtre concerne uniquement l’historique et accepte `toutes`, `attente` ou `notees`. Les dates de confirmation et d’évaluation sont en UTC ISO 8601.
- `POST /admin/chauffeurs/{id}/courses/{course}/evaluation` reçoit `{"note":4,"commentaire":"Bon trajet"}`. Remplacer course par Idcource. Une note entière entre 1 et 5 par course terminée. Commentaire facultatif limité à 500 caractères. Réponses 201 en cas de création, 403 pour un rôle non autorisé, 404 pour une course hors périmètre ou non terminée, 409 pour une note déjà enregistrée et 422 pour une saisie invalide.

Un départ est ponctuel si le signalement ou, à défaut, la confirmation intervient au plus 15 minutes après l’heure prévue. Les courses sans horaire prévu ou sans départ enregistré sont exclues de ce taux. Les quatre compteurs de régularité indiquent les arrivées confirmées par périodes de sept jours, de la plus ancienne à la plus récente, jusqu’à aujourd’hui à Lubumbashi. Le classement retient les dix premiers comptes chauffeurs actifs évalués, par moyenne décroissante, nombre de notes décroissant puis identifiant croissant.

**Parc.** Exemple de `POST /vehicules`. Réduire les capacités proposées par le mobile selon le véhicule réel.

```json
{"Idagence":2,"Idsuccursale":8,"immatriculation":"TEST-001","TypeVehicule":"minibus","marque":"Exemple","Capacite":15,"CapacitePassagers":15,"CapacitePoids":500,"Date_Expir_Assurance":"2099-12-31","visiteTech":"2099-10-30","kilometrage":12000,"proprietaire_type":"agence"}
```

Plafonds passagers à la création — `moto` 1, `taxi` 4, `minibus` 15, `bus` 60. Pour `camion`, saisir les places de cabine. `Capacite` globale de 1 à 60. Propriétaire `chauffeur` avec `Idchauffeur` obligatoire, sinon `agence`. Les états du parc sont `disponible`, `en_mission`, `maintenance` et `hors_service`. Utiliser `GET /vehicules/disponibles` et `GET /chauffeurs/disponibles` avec `Idagence` et `Idsuccursale` pour l’affectation. Vérifier de nouveau les disponibilités après une transition de course.

Le champ `kilometrage` est le dernier relevé réel. Ajouter `km_estimes` pour afficher une estimation. Chaque arrivée confirmée ajoute une seule fois la distance annoncée sur la course, avec repli sur la distance de l’itinéraire. Les courses déjà clôturées avant migration sont exclues.

`PUT /vehicules/{id}/kilometrage` reçoit `kilometrage`, au moins égal au dernier relevé réel. Cette validation ou un relevé d’entretien remet `km_estimes` à zéro. Une simple modification du véhicule conservant le même relevé préserve l’estimation.

Le contrôle horaire `php artisan vehicules:alertes` nécessite le planificateur Laravel actif (`php artisan schedule:work` en développement). Après `php artisan migrate`, les administrateurs actifs de l’agence et de la succursale concernée reçoivent une notification interne `vehicule` par alerte et par phase. Ouvrir la fiche via `resource_id`. Les alertes incluent les documents absents, expirés ou à renouveler dans les 30 jours et les entretiens à 500 km ou moins du seuil estimé. Pour un document, `IdAlertemaintenance` est une chaîne et `seuil_valeur` vaut null.

Exemple de saisie via `POST /vehicules/{id}/maintenances`.

```json
{"reference":"entretien-001","Type_Enum":"vidange","Date_maintenance":"2026-12-15","Kilometrage":12500,"prochain_km":17500,"CoutMaintenance":25000}
```

Types `vidange`, `pneus`, `freins`, `moteur`, `electrique`, `autres`. Réutiliser la référence en cas de nouvelle tentative. Un coût positif produit une dépense liée. Lire ensuite l’historique et `GET /vehicules/{id}/alertes`.

<a id="transport"></a>
## 5. Itinéraires, courses et billets

### Préparer le formulaire

- `GET /courses/succursales?Idagence=2` fournit les destinations de l’agence, y compris pour un responsable limité à sa succursale. L’agence choisit les deux extrémités. Le départ du responsable local est imposé par le serveur. Les succursales doivent être distinctes.
- `POST /itineraries` et `PUT /itineraries/{id}` acceptent `"etapes":[4,7]` dans l’ordre de passage (0 à 3 identifiants de succursales). Omettre le champ conserve les étapes, `[]` les retire. Avec étapes, les deux extrémités sont obligatoires. Toutes les succursales doivent être distinctes et de la même agence (422). Une ligne utilisée refuse le changement d’étapes et la suppression (409).
- En lecture, `etapes` contient les données enregistrées à la sélection (Idsuccursale, nom, ville, adresse). Dans `GET /courses/{id}`, lire `data.itinerary.etapes` et `data.passages` (tableaux ou null). Chaque passage contient `Idsuccursale` et `le` en UTC. Le chauffeur affecté signale uniquement le prochain arrêt pendant la course, avant son signal d’arrivée. Un oubli ne bloque pas la clôture.
- `GET /itineraries` accepte notamment `q`, `page`, `Idagence` et `Idsuccursale`. À la création, fournir `nom`, `adresse_depart`, `adresse_arrivee`, puis, si connus, `Idsuccursale_depart`, `Idsuccursale_arrivee`, `latitude_depart`, `longitude_depart`, `latitude_arrivee`, `longitude_arrivee`, `distance_km_estimee`, `prix_estime` et `prix_base_passager`. Fournir les coordonnées par paire. Les succursales d’une ligne utilisée sont verrouillées.
- `GET /courses/clients?Idagence=2` renvoie les clients dans `data`. `POST /courses/clients` avec `nomClient`, `telephoneClient` et `Idagence` renvoie `data.Idclient` à sélectionner immédiatement. À la création d’une course, le serveur accepte aussi le nom et le téléphone sans identifiant. À défaut, il utilise le client comptoir.
- Si l’agence ou le départ change, effacer les anciennes sélections dépendantes et recharger les options. Les coordonnées d’un itinéraire peuvent être absentes alors qu’elles sont exigées pour créer une course.

### Créer et suivre une course

Exemple de `POST /courses` pour une agence. `Idvehicule` et `Iditinerary` sont facultatifs. Ajouter `Idagence` pour le super administrateur.

```json
{
  "nomCourse":"Lubumbashi vers Likasi",
  "type_course":"mixte",
  "Idsuccursale":8,
  "Idsuccursale_arrivee":9,
  "Idchauffeur":15,
  "Idvehicule":4,
  "Idclient":21,
  "AdresseDepart":"Gare de Lubumbashi",
  "AdresseArrive":"Agence de Likasi",
  "LatitudeDepart":-11.66,
  "LongitudeDepart":27.48,
  "LatitudeArrivee":-10.98,
  "LongitudeArrive":26.73,
  "Distance_Km":120,
  "departureTime":"2026-12-20T08:00:00+02:00",
  "PrixEstime":2000,
  "passengers":3,
  "poids_total":12.5
}
```

Lire `data.Idcource`. Types `passager`, `colis` ou `mixte`. `PrixReel` vaut initialement `PrixEstime` si omis. `Distance_Km` doit être positive. Respecter la casse de `AdresseArrive`, `LatitudeArrivee` et `LongitudeArrive`. `GET /courses` accepte `page`, `statut`, `chauffeur_id`. Le chauffeur reçoit uniquement ses affectations. Les responsables des deux extrémités voient la course.

| Moment | Action HTTP | Conséquence |
|---|---|---|
| Préparation | `PUT /courses/{id}` avec `Idchauffeur` ou `Idvehicule` | Affectation en attente, contrôle des capacités et disponibilités |
| Signal du chauffeur | `POST /courses/{id}/signaler` avec `{"etape":"depart"}` | `depart_signale_le` horodaté par Laravel. La course reste `en_attente` |
| Départ direct ou confirmé | `PUT /courses/{id}` avec `{"statut_enum":"en_cours"}` | Responsable du départ ou administration supérieure. `depart_confirme_le`, `depart_confirme_par`, ressources occupées et colis en transit |
| Passage du chauffeur | `POST /courses/{id}/signaler` avec `{"etape":"passage","Idsuccursale":4}` | `data.passages` actualisé. Doublon ou étape indisponible (409) |
| Signal du chauffeur | `POST /courses/{id}/signaler` avec `{"etape":"arrivee"}` | `arrivee_signale_le` après départ confirmé. Aucun encaissement à ce stade |
| Arrivée directe ou confirmée | `PUT /courses/{id}` avec `statut_enum=termine`, `version_bilan`, `part_confirmee` et, si nécessaire, `motif_ecart` (voir phase B) | Responsable de destination ou administration supérieure. `arrivee_confirme_le`, `arrivee_confirme_par`, libération, réception, règlement et gains |
| Annulation | `PUT /courses/{id}` avec `{"statut_enum":"annulee"}` ou `DELETE /courses/{id}` | Annulation métier et libération des affectations. Une course clôturée est verrouillée |

Lire `bilan_actuel.version` et `montant_agence` sur le détail juste avant la clôture et utiliser sa valeur pour `part_confirmee`. Le montant peut différer de `PrixReel`. En cas de conflit, rafraîchir avant toute nouvelle confirmation. La date planifiée `departureTime` est indépendante des quatre horodatages. Le dispatcher ne confirme pas le départ ou l’arrivée.

### Réserver et émettre un billet

Les courses acceptent `arrivalTime` facultatif en ISO 8601, strictement après `departureTime`. Envoyer null pour effacer l’arrivée prévue. Les deux horaires sont saisis par l’utilisateur.

#### Plan des sièges

Les administrateurs autorisés à modifier un véhicule peuvent appeler `PUT /vehicules/{vehicule}/plan-sieges` avec `{"disposition":"2+2","bloques":[3,8]}`. Le corps remplace le plan complet. Dispositions acceptées `1+1`, `1+2`, `2+1`, `2+2`, `2+3`. Les deux chiffres indiquent les places à gauche et à droite de l’allée. Les numéros progressent de gauche à droite puis de l’avant vers l’arrière, sans compter le conducteur. Envoyer un tableau vide pour débloquer toutes les places. Réponse 200 avec le véhicule sous `data`, 403 hors périmètre, 422 pour un plan invalide, 409 en cas de course en cours ou de conflit avec une réservation.

Le véhicule et la fiche course exposent `plan_sieges`. En attente, la course suit le plan du véhicule. Au départ, le serveur conserve le plan et la capacité de cette course. Sans disposition, le mobile affiche 1+1 jusqu’à 5 places, 1+2 jusqu’à 18 et 2+2 au-delà. La capacité physique inclut les places bloquées. Les soustraire ainsi que les réservations actives pour calculer le solde disponible. Un billet émis peut rester à payer. Pour une réservation de groupe, utiliser les règlements par voyageur.

Pour réserver ou modifier, `sieges` est une liste facultative de numéros distincts de 1 à `capacite_sieges`, de longueur `nombre_sieges`. Si elle est omise à la création, le serveur affecte les premières places libres. Conflit 409 si un siège est pris ou bloqué. Lire les places occupées dans les passagers non annulés de la course.

**Étape 24A**. Pour trois sièges, envoyer par exemple `{"nomPassager":"Patrick","nombre_sieges":3,"accompagnants":["Sarah","Michel"],"sieges":[2,3,4]}` en complément du tarif et de la course. Les accompagnants suivent le premier voyageur dans l’ordre des sièges. Fournir un nom par place supplémentaire à la création et lors d’un changement d’effectif. Pour compléter les anciens dossiers déjà émis, envoyer uniquement `accompagnants` par PUT. Seuls les noms manquants sont alors modifiés.

L’émission via `POST /passagers/{id}/billet` confirme la réservation. Parcourir `data.voyageurs[]` (id, nom, siege, billet, embarque_le). Chaque QR encode le seul numéro individuel. Le champ historique `data.billet` désigne le premier voyageur. Afficher le tarif unitaire par billet et compter le total de réservation une seule fois.

Avant le départ, envoyer `POST /courses/{id}/embarquement` avec `{"billet":"MTK-0123456789ABCDEF"}`. Lire `voyageur` pour la personne contrôlée et `data` pour la réservation actualisée. Le champ `data.embarque_le` est renseigné après le dernier contrôle. Un billet annulé, inconnu sur cette course ou sans nom renvoie 422. Un second contrôle ou une annulation après le premier embarquement renvoie 409. Le manifeste exclut les réservations annulées. Présenter un avertissement avant le départ si un voyageur reste sans contrôle.

`GET /passagers?Idcource=42&page=1` liste les voyageurs. Pour une course passager ou mixte en attente, réserver via `POST /passagers`.

```json
{"Idcource":42,"nomPassager":"Alex","telephone":"0990000002","nombre_sieges":2,"tarif_unitaire":1000,"devise":"CDF","reference":"reservation-42-1"}
```

#### Recherche publique de voyages

`GET /voyages?depart=Beni&arrivee=Goma&date=2026-12-27&tri=heure&page=1` est accessible sans jeton, avec une limite de 60 requêtes par minute. Tous les paramètres sont facultatifs. Les villes acceptent une recherche partielle de 80 caractères maximum. La date correspond au jour de départ à Lubumbashi. Le tri `heure` privilégie le départ le plus proche et `prix` affiche les tarifs les plus bas en premier, puis les tarifs inconnus. Pagination de 15 voyages.

```json
{"current_page":1,"last_page":1,"total":1,"data":[{"id":42,"agence":"Agence exemple","depart":"Beni","arrivee":"Goma","depart_le":"2026-12-27T06:00:00.000000Z","arrivee_le":null,"tarif_cdf":"25000.00","places_libres":8,"limite_guichet":"2026-12-27T04:00:00.000000Z"}]}
```

Les heures sont en UTC. Le tarif de base par place provient de l’itinéraire, jamais du prix total de la course. Une valeur null indique un tarif ou une capacité à confirmer. Zéro place indique un départ complet. Les places bloquées et les réservations actives sont déduites. La consultation ne réserve aucun siège.

Les administrateurs peuvent envoyer `{"publiee":true}` à la création ou à la modification d’une course et `{"publiee":false}` pour la retirer. Les courses restent privées par défaut. Il faut deux succursales, une agence active et un départ futur avec passagers. Les courses déjà signalées au départ, annulées, terminées ou en mode encaissement direct ne figurent pas dans la recherche.

#### Espace personnel du voyageur

L’identité voyageur est indépendante du personnel. Les requêtes authentifiées de cette rubrique emploient le jeton Bearer voyageur. Ne jamais partager le jeton du personnel. L’inscription et la connexion renvoient `token` et `profil` (id, nom, email, telephone). Le jeton est créé pour 30 jours au maximum.

- `POST /voyageur/inscription` attend nom, telephone, email, password et password_confirmation. Le mot de passe comporte au moins huit caractères. Réponse 201.
- `POST /voyageur/connexion` attend email et password.
- `PUT /voyageur/mot-de-passe` exige le jeton voyageur, `current_password`, `password` (8 caractères minimum, 72 octets maximum, différent du mot de passe actuel) et `password_confirmation`. Succès 204, les autres sessions sont révoquées. Données invalides 422. Limite de cinq tentatives en dix minutes.
- `GET /voyageur/profil` lit le profil. `PUT /voyageur/profil` modifie nom et telephone. `POST /voyageur/deconnexion` révoque la session courante (204).
- `GET /voyageur/voyages/{id}/sieges` retourne capacite, plan, occupes, tarif_cdf, depart_le, depart, arrivee et agence. Aucun nom de passager. Utiliser l’identifiant public de la course.
- `POST /voyageur/reservations` associe chaque siège au nom de même position. Le serveur contrôle le tarif par place et les places sous verrou. Une seule réservation en attente par compte et par course, de 1 à 20 personnes. Réutiliser la même référence et le même contenu après une interruption (201 puis 200). Un conflit renvoie 409.

```json
{"voyage":42,"reference":"reservation-mobile-123","sieges":[1,3],"noms":["Marie","Alex"],"tarif_cdf":"25000.00"}
```

La réponse contient id et echeance_le. L’échéance est calculée à partir du départ prévu, selon la marge de la course. Le règlement au guichet déclenche l’émission. Le client ne peut ni modifier le tarif ni déclarer un paiement.

- `GET /voyageur/reservations?page=1` retourne data, current_page et last_page. Chaque page contient au plus 10 dossiers du compte connecté. Les états sont attente, confirmee, expiree et annulee. Une confirmation signifie que les billets ont été émis. Afficher le montant encaissé séparément. Le champ billet de chaque voyageur sert directement de contenu au QR et devient null après son embarquement, annulation ou départ.
- `GET /voyageur/reservations?page=1&wallet=1` ajoute `pending` (réservations en attente avec échéance future) et `wallet`, une liste indépendante de la pagination et triée par départ croissant. Elle regroupe les réservations confirmées à venir avec au moins un billet à contrôler. Remplacer la copie locale à chaque succès, même lorsque la liste est vide. Masquer les QR sans billet, déjà contrôlés ou dont le départ prévu est passé. Hors connexion, afficher la date de synchronisation. Le serveur reste responsable de la validation.
- `GET /voyageur/reservations/{id}/billets/{person}` renvoie le PDF A5 individuel (`application/pdf`, `no-store`). Utiliser le jeton du titulaire, l’identifiant de réservation et `voyageurs[].id` pour `{person}`. Le numéro de siège ne sert pas d’identifiant. Réponse 404 pour un dossier inaccessible ou un passager étranger au dossier, 409 si le billet est indisponible. Le reçu de paiement reste distinct.
- `DELETE /voyageur/reservations/{id}` libère tout le groupe en attente (204). Les billets émis et les dossiers encaissés doivent être traités par l’agence.

#### Paiement au guichet des réservations voyageurs

Le formulaire de course accepte `marge_guichet` en minutes (30, 60, 120, 360 ou 1440, défaut 120). La recherche publique et le plan du voyageur renvoient `limite_guichet` en UTC. À cette heure la réservation autonome ferme et les dossiers impayés expirent. Le guichet peut toujours effectuer une vente directe. La modification d’une course ne peut pas raccourcir une échéance déjà accordée. Un report du départ recalcule l’échéance des réservations au guichet en attente.

Les nouvelles réservations voyageurs portent `au_guichet=true`. Le client présente son numéro de dossier à la succursale de départ. Les administrateurs de l’agence et de cette succursale reçoivent une notification interne de type course à la réservation et à l’annulation client.

Après réception effective des espèces, envoyer à `POST /passagers/{id}/reglements` le montant reçu en centimes de CDF, entre le minimum de la réservation et son total (phase K). Exemple pour 5 000 CDF avec le dossier 42 :

```json
{"guichet":true,"reference":"guichet-42","nature":"paiement","mode":"especes","centimes":500000}
```

Le serveur enregistre le reçu et émet un billet par voyageur dans la même transaction. Réutiliser la référence en cas de reprise. Une avance est refusée (422), tout comme une émission seule pour un dossier payant au guichet (409). Les anciennes réservations et les dossiers saisis par le personnel gardent leur fonctionnement.

#### Réservation administrative avec échéance

`GET /courses?compact=1&reservation=1` restreint la liste aux départs accessibles à la billetterie, en attente et sans départ signalé. Les courses de colis seuls ou avec encaissement direct sont exclues. Les résultats sont paginés et acceptent `q`. Le champ `places_libres` vaut zéro quand la course est complète et null en l’absence de capacité définie. Le serveur revérifie les sièges à l’enregistrement.

`POST /passagers` accepte en plus `duree_minutes` (15, 30, 60, 120). Exemple de réservation temporaire avec siège choisi :

```json
{"Idcource":42,"nomPassager":"Alex","nombre_sieges":1,"sieges":[3],"tarif_unitaire":1000,"devise":"CDF","reference":"reservation-42-2","duree_minutes":30}
```

Sans durée, aucune expiration automatique. La création fixe `echeance_le` en UTC. Une modification ou une reprise avec la même référence ne prolonge pas le délai. L’émission du billet supprime l’échéance. Pour une réservation expirée sans billet ni encaissement, `expire_le` et `annule_le` sont renseignés. Une tentative d’émission après expiration renvoie 409. Conserver le dossier et utiliser une nouvelle référence pour réserver de nouveau.

La capacité provient du véhicule ou des places prévues. Utiliser `POST /passagers/{id}/billet` pour émettre, `PUT /passagers/{id}` pour modifier et `DELETE /passagers/{id}` pour annuler si le dossier le permet. Émettre ou annuler les réservations avant le départ. Le mode historique `tarif_paye` encaisse directement et ne se mélange pas aux réservations `tarif_unitaire` sur la même course.

### Dépenses et rentabilité

`GET /courses?compact=1&page=1` conserve la pagination et le filtre statut. Le paramètre facultatif `q` recherche un nom, une adresse de départ ou d’arrivée ou un numéro de course (`q=%239` pour #9). Utiliser cette projection pour les cartes de liste. Charger les relations avec le détail de la course.

`GET /finances/affectations` renvoie `data.courses` et `data.vehicules` pour le formulaire de dépense. Le superAdmin indique `Idagence`. Le filtre facultatif `Idsuccursale` est limité au périmètre du compte. Le chauffeur voit uniquement ses courses et ne sélectionne pas directement de véhicule.

`POST /depenses` accepte les champs facultatifs `Idcource`, `Idvehicule`, `litres` et `poste`. Une course détermine le véhicule et la succursale. Les postes `peage`, `stationnement` et `mission` utilisent la catégorie `autre`, et `reparation` utilise `maintenance`. Le volume positif à deux décimales maximum est réservé au carburant.

```json
{"reference_saisie":"fuel-0001","Idcource":42,"Libelle":"Plein au départ","typeDepense_ENUM":"carburant","Montant":"50000.00","litres":"15.25","devise":"CDF","mode_paiement_Enum":"especes","Date_Depense":"2026-12-21"}
```

`GET /finances/rentabilite?devise=CDF` est réservé aux administrateurs. Préciser CDF ou USD et, si nécessaire, les filtres du bilan (agence, succursale, du, au). Lire `data.total`, `courses`, `vehicules`, `itineraires` et `succursales`. Montants en centimes pour recettes, depenses, resultat, carburant et postes. Le volume est exprimé en centilitres achetés. L’identifiant 0 regroupe les écritures non affectées. Chaque axe représente le même journal sous un angle différent. Ne pas additionner les axes. Les paiements de billets ne sont pas ajoutés aux recettes de clôture.

### Caisse journalière

`GET /finances/caisse?jour=2026-12-21&devise=CDF`. Administrateurs uniquement. `jour` (Lubumbashi, au plus aujourd’hui) et `devise` (CDF ou USD) obligatoires. Le superAdmin précise `Idagence`. Un administrateur local reste limité à sa succursale. Sans filtre `Idsuccursale`, l’agence voit les cumuls de toutes ses succursales et les opérations non affectées (id 0).

Tous les montants sont en centimes. `data.total` et `data.succursales[]` indiquent billets, rembourses, colis, colis_rembourses, autres, depenses, especes (net), fond et theorique (fond + espèces nettes). Le détail contient aussi agents, modes (nets), impayes et session. Le journal compte les mouvements à leur date réelle. Pour les courses à billets, la part agence automatique est exclue des entrées. Les champs agence et chauffeur ventilent les courses clôturées ce jour en CDF. Les champs attendu et creances concernent les billets émis et non annulés du jour de départ confirmé, à défaut prévu, à défaut de création de la course. Les créances sont actualisées jusqu’à la clôture de la caisse.

Pour parcourir les clôtures, utiliser `GET /finances/caisse/historique` avec le même périmètre et la même devise. Le paramètre `jour` est la borne supérieure incluse. Le résultat paginé dans `data` contient 15 clôtures par page, les plus récentes en premier. Les montants `compte` et `ecart` sont en centimes. Pour retrouver le bilan figé, ouvrir la journée avec la succursale et la devise de la ligne.

`POST /finances/caisse` avec les mêmes paramètres et une succursale obligatoire. Ouverture pour aujourd’hui, clôture possible pour une journée ouverte. Transmettre le dernier solde théorique affiché avant clôture et justifier tout écart. Succès 200, périmètre interdit 403, saisie invalide 422, conflit de solde ou d’état 409.

```json
{"action":"ouvrir","jour":"2026-12-21","devise":"CDF","Idsuccursale":4,"centimes":1000000}
```

```json
{"action":"fermer","jour":"2026-12-21","devise":"CDF","Idsuccursale":4,"centimes":1480000,"theorique":1500000,"motif":"Manquant de 200 CDF"}
```

La clôture fige le bilan et bloque les écritures de cette succursale pour la journée et la devise, y compris les annulations et les mouvements automatiques. Finaliser les opérations avant la clôture. Une journée sans ouverture accepte les mouvements, mais ne peut être clôturée sans fond initial.

### Règlements en CDF

`GET /passagers/{id}/reglements` liste les reçus de la réservation par identifiant décroissant. `POST /passagers/{id}/reglements` enregistre un mouvement déjà effectué pour un billet émis, non annulé, au tarif unitaire. Même périmètre que la billetterie. Le dispatcher peut encaisser, les remboursements sont réservés aux administrateurs.

```json
{"reference":"guichet-3-20261221-001","nature":"paiement","mode":"m_pesa","centimes":2500000,"voyageur_id":18}
```

Montant entier en centimes (ici 25 000 CDF). Modes acceptés : `especes`, `carte_bancaire`, `m_pesa`, `orange_money`, `airtel_money`. Pour `remboursement`, ajouter un `motif`. Sans `voyageur_id`, la répartition suit l’ordre des voyageurs pour une avance, l’ordre inverse pour un remboursement. Un dépassement annule tout le mouvement (409). Une nouvelle référence par opération, identique en cas de nouvelle tentative. Réponse 201, 200 en cas de répétition identique, 409 en cas de réutilisation différente.

Le reçu `data` contient notamment `id`, `agent_id`, `Idsuccursale`, `created_at`, `centimes` et `repartition[]` (id voyageur, siège, billet, centimes et solde_centimes après opération). Éviter de reproduire les codes d’embarquement sur le reçu. Le net de la réservation est `tarif_paye` en CDF, le net individuel `voyageurs[].paye_centimes` en centimes. Pour les anciens billets sans mouvement, aucun paiement n’est déduit de la clôture historique.

Le contrôle accepte `solde_confirme` en centimes pour vérifier le montant affiché (409 si changement). Un solde positif demande confirmation dans le mobile. Toute annulation de course ou de réservation avec encaissement net positif sur ces billets exige un remboursement préalable. La clôture continue à comptabiliser la part agence une seule fois, indépendamment de ce journal. Aucun transfert opérateur automatique.

Pour appliquer un tarif calculé, envoyer `PrixReel` avec `appliquer_billets: true` pour une course passager ou `appliquer_fret: true` pour une course colis, avant le départ. Le serveur recalcule et vérifie le total en CDF. Ne pas réencaisser des montants déjà enregistrés.

<a id="colis"></a>
## 6. Expédition et retrait des colis

`GET /colis?compact=1&page=1` conserve la pagination et les filtres. La liste mobile charge le trajet, le nom de l’accompagnateur et la succursale de destination. Elle exclut les fiches client, les billets des passagers et les plans de sièges.

`POST /colis` enregistre l’envoi au départ. Exemple avec calcul au poids.

```json
{"reference":"envoi-42-1","payeur":"destinataire","Idagence":2,"Idsuccursale":8,"Idsuccursale_destination":12,"nomExpediteur":"Marie","TelephoneExpedit":"0990000003","nomDestinateur":"Paul","telephone_destinataire":"0990000004","Poids":2.5,"methode_calcul_prix":"poids","tarif_kg":200,"devise":"CDF"}
```

Pour le mode `manuel` fournir `prix`. La création renvoie `data.Idcolis`, `data.CodeColis` et un code `otp` au premier niveau. Le présenter à l’opérateur pour transmission au destinataire. Ne pas conserver le code dans les journaux ou le cache applicatif.

1. Ajouter directement `Idcource`, et éventuellement `Idpassager`, ou chercher les envois libres via `GET /colis?pour_course=42&libre=1` puis appeler `POST /courses/42/colis` avec `{"colis_ids":[11,12]}`. Les colis doivent correspondre à l’agence, à la succursale de départ et à celle d’arrivée de la course. Hors course, fournir `Idsuccursale_destination` (même agence, distincte du départ). Avec `Idcource`, la destination peut être déduite de la course. La réception effective utilise toujours `Idsuccursale_reception` et `recu_le`.
   Depuis le colis, `GET /colis/{id}/courses?page=1` renvoie les courses en attente du même trajet par pages de 15 dans `data`. Le serveur vérifie encore le poids lors de l’affectation. Un ancien colis sans destination hérite de la première arrivée retenue. Sur mobile, seul `CodeColis` est partagé via WhatsApp.
2. Au départ confirmé, les colis passent de `enregistre` à `en_transit`. À l’arrivée confirmée, Laravel renseigne `Idsuccursale_reception` et `recu_le` pour tous les colis transportés. `Idsuccursale` conserve l’origine.
3. Le responsable de destination valide le code via `PUT /colis/{id}` avec `{"statut_enum":"livre","otp_saisi":"123456"}`. Conserver le code sous forme de chaîne. Validité sept jours, cinq échecs au maximum. `POST /colis/{id}/code` renouvelle le code et invalide le précédent.
4. Après remise physique, envoyer `{"statut_enum":"recupere"}` au même chemin. `recupere_le` et `retire_par` tracent le retrait. Pour un colis réceptionné avec destination, seul `adminSuccursale` de cette destination valide ces deux actions. Le départ conserve le suivi.

**Piège d’affichage** — `recu` est un filtre de liste, pas une valeur à envoyer en écriture. Une ligne reçue peut encore avoir `statut_enum = en_transit`. Vérifier `recu_le`.

| Filtre `GET /colis?statut=…` | Affichage |
|---|---|
| `enregistre` | À envoyer, affecté ou libre |
| `en_transit` | En route, sans date de réception |
| `recu` | À destination, en attente de retrait, y compris si le code a déjà été validé |
| `livre` | Code validé, retrait restant à confirmer |
| `recupere` | Retiré |
| Filtre omis | Historique accessible, recherche `code` sur référence publique ou noms |

<a id="finance"></a>
## 7. Caisse, commissions et paie

Les journaux `GET /transactions-finances` et `GET /depenses` acceptent le paramètre facultatif `q` de 100 caractères maximum. La recherche porte sur le libellé, le nom ou numéro de course et, pour les recettes, la référence de paiement. Elle précède la pagination et conserve les restrictions d’accès. Le bilan et les exports restent indépendants de cette recherche.

`GET /finances/rapport` agrège toutes les pages. Les journaux `GET /depenses` et `GET /transactions-finances` acceptent `page`. Filtres communs — `Idagence`, `Idsuccursale`, `devise`, `date` ou intervalle `du` / `au` inclus en heure de Lubumbashi. Exemple de réponse partielle.

```json
{"success":true,"data":{"CDF":{"recettes":2000,"depenses":500,"solde":1500,"commissions":0}}}
```

Lire séparément `CDF` et `USD`, gérer les clés absentes. Les agrégats incluent également `categories` et `agences`. Les commissions du rapport sont déjà comprises dans les recettes.

| Saisie | Champs spécifiques |
|---|---|
| `POST /depenses` | `Libelle`, `Montant`, `Date_Depense`, `typeDepense_ENUM` parmi `carburant`, `salaire`, `maintenance`, `assurance`, `taxe`, `autre` |
| `POST /transactions-finances` | `description`, `montant`, `Date_Paiement`, `Type_Transaction_Enum` parmi `autre`, `abonnements`, `course`, `colis` |

Champs communs — `reference_saisie` stable par opération, `devise`, `mode_paiement_Enum` et périmètre. Dates non futures, montants strictement positifs avec deux décimales maximum. Modes `especes`, `carte_bancaire`, `m_pesa`, `orange_money`, `airtel_money`.

```json
{"Libelle":"Péage","Montant":"500.00","Date_Depense":"2026-12-18","typeDepense_ENUM":"autre","devise":"CDF","mode_paiement_Enum":"especes","reference_saisie":"peage-42-1"}
```

Le chauffeur peut saisir une dépense de service hors salaire sans accéder au journal. Ne pas renvoyer une nouvelle référence pour une tentative identique. Annuler une saisie manuelle par `POST /depenses/{id}/annuler` ou `POST /transactions-finances/{id}/annuler` avec `motif_annulation`. Les écritures automatiques ne s’annulent pas par ce chemin.

### Paie mensuelle

- L’adhérent est réglé par course. Les frais et la propriété du véhicule peuvent modifier le partage. Afficher `frais_fret`, `montant_agence` et `montant_chauffeur` renvoyés.
- Pour le salarié, la commission sur la part agence est enregistrée à la clôture. La préparation mensuelle additionne la base courante, les commissions enregistrées et les primes, puis retranche les déductions. Le net doit être positif.
- `GET /admin/chauffeurs/{id}/salaires` retourne les fiches du compte. Envoyer à `POST /admin/chauffeurs/{id}/salaires` le corps `{"Mois":12,"Annee":2026,"Primes":"50","Deduction":"20"}`. Ajouter `revision` pour recalculer une fiche en attente.
- `POST /admin/chauffeurs/{id}/salaires/{salary}/payer` reçoit `{"revision":1,"mode_paiement":"especes"}`. Utiliser la dernière révision. Cette action confirme un versement déjà effectué et crée une seule dépense en CDF. Elle ne transfère aucun fonds. Une fiche payée est figée, même si d’autres courses se terminent ensuite.
- `GET /chauffeur/salaires` expose seulement les fiches payées du chauffeur connecté. Éviter toute seconde saisie manuelle pour les salaires, entretiens et recettes déjà comptabilisés.

<a id="support"></a>
## 8. Support à deux niveaux

Les tickets de support sont indépendants des billets passagers. Les deux files utilisent les mêmes chemins, avec une portée déterminée côté serveur.

| `niveau` | Création et consultation | Attribution et traitement |
|---|---|---|
| `interne` | Chauffeur ou dispatcher pour ses propres demandes, administrateur de succursale pour sa succursale, administrateur d’agence pour son agence | Responsables locaux ou de l’agence |
| `motoka` | Administrateurs d’agence ou de succursale dans leur périmètre. Le super administrateur consulte les demandes techniques des agences | Super administrateur uniquement |

**Liste.** `GET /support?niveau=interne&statut=ouvert&page=1`. Recherche `q` par numéro, sujet ou catégorie. Le filtre facultatif `priorite` accepte `basse`, `moyenne`, `haute` ou `urgente`. Envoyer explicitement `niveau` pour séparer les onglets. Sans ce filtre, la liste réunit les demandes visibles par le compte.

**Création.** `POST /support` renvoie 201 et `data.IdTicketSupp`. Le serveur génère `numero_ticket` et impose `ouvert`. Le niveau par défaut est `interne`. Sujet et catégorie de 50 caractères maximum, message de 3 000 maximum. Priorités `basse`, `moyenne`, `haute`, `urgente`.

```json
{"niveau":"interne","sujet":"Péage à vérifier","categorie":"Finances","priorite_ENUM":"haute","message":"Le péage figure-t-il dans la caisse de la succursale ?"}
```

**Transmission.** Depuis un ticket interne ouvert ou en cours, un administrateur peut rédiger un résumé technique. Envoyer un nouveau `POST /support` avec `source_id`. Omettre ce champ pour une demande technique autonome.

```json
{"niveau":"motoka","source_id":27,"sujet":"Actualisation du bilan","categorie":"Synchronisation","priorite_ENUM":"haute","message":"Le bilan reste inchangé après actualisation."}
```

Une seule transmission par ticket. La conversation interne n’est pas copiée. Le lien `technique` apparaît sur le détail interne pour les gestionnaires. Les deux statuts restent indépendants.

**Détail.** `GET /support/{id}` retourne `data` avec `utilisateur`, `agence`, `responsable`, `messages`, `peut_gerer` et `responsables`. Afficher séparément la demande initiale `message`, les réponses et les événements `evenement`. Utiliser `peut_gerer` et les candidats de la réponse pour construire les actions. Un administrateur d’agence peut répondre à Motoka sans traiter lui-même la demande technique.

| Opération | Méthode et chemin | Corps minimal |
|---|---|---|
| Répondre | `POST /support/{id}/messages` | `{"message":"Vérification en cours."}` |
| Attribuer | `PATCH /support/{id}` | `{"responsable_id":17}` |
| Commencer | `PATCH /support/{id}` | `{"statut_ENUM":"en_cours"}` |
| Résoudre | `PATCH /support/{id}` | `{"statut_ENUM":"resolu","resolution":"Bilan actualisé."}` |
| Fermer | `PATCH /support/{id}` | `{"statut_ENUM":"ferme"}` |

Réponse 204 pour ces opérations, puis relire le détail et la liste. Parcours obligatoire `ouvert → en_cours → resolu → ferme`. Résolution obligatoire, au plus 3 000 caractères. Aucune réponse après fermeture. Ne pas confondre le filtre `statut` et la propriété `statut_ENUM`.

<a id="notifications"></a>
## 8.1. Notifications personnelles

Toutes les routes requièrent une session. La boîte est filtrée par compte, rôle, agence et succursale au moment de l’émission. Les messages sont créés avec les opérations métier, sans reprise rétroactive. La consultation se fait dans l’application. Actualiser toutes les 20 secondes lorsque le client est actif.

| Requête | Réponse |
|---|---|
| `GET /notifications?page=1&non_lues=1` | Page Laravel de 20 lignes sous `data`, dernières en premier. Le filtre facultatif `type` accepte `course`, `colis`, `retrait`, `support`, `vehicule`, `abonnement` ou `salaire` et se combine avec `non_lues` |
| `GET /notifications/{id}` | Détail dans le périmètre courant, sinon 404. Le push fournit uniquement `notificationId` dans les données. |
| `GET /notifications/push` | Session Bearer. Retourne `{"disabled":[],"devices":1,"registered":true}`. Le compteur concerne le compte et registered la session. |
| `PUT /notifications/push` | Remplace les catégories désactivées pour tous les appareils, par exemple `{"disabled":["course","colis"]}`. Même liste de catégories que le filtre type. |
| `PUT /notifications/push/appareil` | Enregistre `{"platform":"android","token":"ExpoPushToken[example123]"}` ou la plateforme ios. Les anciennes alertes ne sont pas renvoyées. |
| `DELETE /notifications/push/appareil` | Désactive la session courante. La révocation de la session supprime aussi cet enregistrement. |
| `GET /notifications?q=Goma` | Recherche dans le titre et le message sur toutes les pages. Maximum 100 caractères. Compatible avec type et non_lues. |
| `POST /notifications/lire-selection` | 204. Exemple `{"jusqua":125,"type":"course","q":"Goma"}`. Au moins un filtre type ou q est obligatoire. Seules les alertes correspondantes jusqu’à cet identifiant sont marquées comme lues, toutes pages confondues. |
| `GET /notifications/compteur` | `{"non_lues":3}` |
| `POST /notifications/marquer-lue/{id}` | 204, répétable. Une notification hors périmètre retourne 404 |
| `POST /notifications/tout-lire` | 204. Envoyer `{"jusqua":125}` avec le plus grand identifiant affiché pour préserver les nouvelles alertes |

Chaque ligne expose `IdNotification`, `titre`, `message`, `type`, `resource_id`, `created_at`, `isRead` et `lu_le`. Après lecture, actualiser le compteur et les pages. Toujours relire la ressource cible avec les droits actuels.

| Type | Destinataires et navigation |
|---|---|
| `course` | Affectation au chauffeur. Signalement aux responsables des deux étapes et de l’agence. Confirmation ou annulation également au chauffeur. Ouvrir la course par son identifiant |
| `colis` | À l’arrivée, une alerte groupée par course pour la destination, y compris la personne qui confirme. Ouvrir les colis reçus |
| `retrait` | Départ et agence après retrait. L’identifiant est celui du colis et le message contient son code public, jamais le code de remise |
| `support` | Création, réponse, attribution et traitement selon le niveau et le périmètre. Ouvrir le ticket sans reproduire sa conversation dans l’alerte |
| `salaire` | Chauffeur après versement. Ouvrir ses fiches payées |

Sauf pour les colis à remettre, l’auteur de l’action ne reçoit pas sa propre alerte.

<a id="recette"></a>
## 9. Recette pour l’équipe web

Sur une base de développement isolée, reproduire le scénario de `tests/course.integration.cjs` du dépôt mobile. Les valeurs ci-dessous servent de points de contrôle. Utiliser les clés obtenues à chaque étape.

| Compte | Action | Résultat attendu |
|---|---|---|
| Agence | Créer deux succursales, leurs responsables et un chauffeur salarié à 10 % | Un compte chauffeur et un identifiant de profil distincts dans le contrat |
| Départ | Créer un client, une course à 2 000 CDF et un colis, puis le charger | Départ imposé, destination sélectionnée, colis à envoyer |
| Chauffeur | Signaler le départ | Horodatage visible, statut en attente |
| Départ | Confirmer | Course en cours, colis en transit |
| Chauffeur | Déclarer deux fois le même péage de 500 CDF avec la même référence, ouvrir un ticket interne et signaler l’arrivée | Une seule dépense, ticket visible au départ |
| Arrivée | Vérifier le périmètre, confirmer l’arrivée puis essayer une seconde clôture | Ticket de l’autre succursale inaccessible, un colis reçu, seconde clôture refusée |
| Départ puis arrivée | Essayer la remise au départ, valider le code à destination et confirmer le retrait | Refus au départ, un colis retiré à destination |
| Agence | Vérifier le rapport et le chauffeur | 2 000 CDF de recettes, 500 CDF de dépenses, solde 1 500 CDF avant paie, un trajet terminé et 200 CDF de gains |
| Responsables et plateforme | Transmettre un résumé technique, traiter chaque niveau séparément | Aucun partage automatique de la discussion interne, aucune clôture en cascade |

Après mutation, invalider les listes et détails concernés, y compris les disponibilités, la caisse, la paie et les indicateurs chauffeur. Après transmission, recharger les deux files. Prévoir une actualisation entre appareils distincts.

### Limites actuelles

`GET /dashboard` renvoie un accueil et le compte.

### Statistiques des administrateurs

`GET /dashboard/statistiques?jours=30&devise=CDF` sous Sanctum. Les paramètres facultatifs sont `jours` (7, 30 par défaut ou 90), `devise` (CDF par défaut ou USD), `au` (AAAA-MM-JJ inclus, au plus aujourd’hui à Lubumbashi, valeur par défaut), `Idagence` et `Idsuccursale`. Le superAdmin peut filtrer les agences. Les administrateurs locaux restent limités à leur agence ou succursale.

Dans `data`, `du`, `au` et `devise` décrivent la fenêtre. Les objets `actuel` et `precedent` contiennent `recettes`, `depenses` et `solde` hors annulations sur deux périodes consécutives de même durée. Les tableaux `serie` (date, jours vides inclus), `succursales` et `vehicules` (id, nom) reprennent ces trois montants. Le solde par véhicule couvre uniquement les recettes liées aux courses moins les frais d’entretien et les autres dépenses rattachées au véhicule. Les totaux par véhicule peuvent donc différer du bilan global.

`courses_terminees` et `chauffeurs` (id, nom, courses, km) dépendent de `terminee_le` et du lieu de départ, indépendamment de la devise. `immobilises` compte les véhicules actuellement en maintenance ou hors service.

### Suivi GPS par course

- `POST /courses/{id}/positions` reçoit `{"latitude":-11.6,"longitude":27.5,"precision_m":12}` (précision facultative en mètres). Chauffeur affecté uniquement, course en cours avant le signal d’arrivée. Réponse 204, fréquence excessive 429 (10 secondes minimum), suivi fermé 409.
- `GET /courses/{id}/positions` renvoie `data` (points chronologiques avec `created_at` UTC du serveur, sur 24 h) et `actif` (course ouverte aux envois, sans garantie de partage). Lecture par le chauffeur affecté, superAdmin, administrateur d’agence ou administrateurs des succursales de départ et d’arrivée. Ne pas mettre en cache durablement. Vérifier la fraîcheur du dernier point.
- Le mobile partage uniquement sur demande au premier plan. Activer le planificateur Laravel pour la purge horaire.

### Flotte en circulation

`GET /flotte` renvoie `data[]` pour les courses en cours avant signalement d’arrivée. Champs : `id` (course), `nom`, `vehicule`, `chauffeur`, `latitude`, `longitude`, `le` (UTC), `alertes`. Le dernier point peut être absent ou ancien. Lecture réservée aux administrateurs dans leur périmètre de départ ou d’arrivée. Actualisation mobile toutes les 15 secondes. Alertes calculées à la lecture, sans notification push. Départ en retard au-delà de 15 minutes, signal interrompu au-delà de deux minutes, arrêt prolongé après dix minutes à moins de 100 mètres avec relevés espacés de deux minutes maximum.

### Documents imprimables

Tous les appels exigent le jeton Sanctum. Télécharger le corps binaire en Blob ou ArrayBuffer avec les filtres de l’écran. Le format par défaut est `pdf`. Ajouter `format=xlsx` uniquement aux trois rapports compatibles. Les réponses portent `Content-Disposition: attachment` et `Cache-Control: private, no-store`. Les erreurs sont renvoyées en JSON si le client demande `Accept: application/json`.

| GET | Identifiant et paramètres | Formats |
|---|---|---|
| `/documents/billet/{id}` | Course et paramètre obligatoire `voyageur` (identifiant individuel). Contrôle de validité à l’export et au scan. | PDF |
| `/documents/manifeste/{id}` | Course, périmètre billetterie. Les QR et codes de billet sont exclus. | PDF, XLSX |
| `/documents/recu/{id}` | Identifiant du règlement ou remboursement, périmètre billetterie | PDF |
| `/documents/colis/{id}` | Identifiant du colis, mêmes droits que la fiche | PDF |
| `/documents/caisse` | Filtres de la caisse avec jour, devise, succursale, agence si superAdmin. Clôture obligatoire (409). | PDF, XLSX |
| `/documents/finances` | Filtres du rapport financier, notamment du, au, devise, Idagence et Idsuccursale | PDF, XLSX |

`POST /documents/logo/{id}` reçoit le champ fichier `logo` en multipart pour l’agence indiquée. PNG ou JPEG de 2 Mo et 2 400 pixels par côté maximum. Réponse 204. Seuls superAdmin et l’administrateur de l’agence peuvent remplacer ce logo. Les URL distantes ne sont pas téléchargées.

### Fonctions complémentaires

Les alertes d’entretien sont disponibles. Le mobile ouvre Google Maps pour le guidage et permet de supprimer une ligne inutilisée.

<a id="routes"></a>
## 10. Inventaire des routes Laravel

Relevé par `php artisan route:list --path=api --json`. Les 124 déclarations incluent une route de prestataire. Les chemins incluent ici le préfixe `/api`. Les paramètres entre accolades sont remplacés par les identifiants réels. Une ligne regroupe les verbes d’une même déclaration, sans afficher `HEAD`. « Session » désigne le middleware Sanctum. Les règles de rôle et de périmètre s’ajoutent à cette vérification. Le webhook du prestataire de transport est hors du parcours web.

| Verbe | Chemin | Accès | Traitement |
|---|---|---|---|
| GET | `/api/abonnements` | Session | `AbonnementController@index` |
| GET | `/api/abonnements/{abonnement}` | Session | `AbonnementController@show` |
| PUT / PATCH | `/api/abonnements/{abonnement}` | Session | `AbonnementController@update` |
| GET | `/api/admin/chauffeurs` | Session | `ChauffeurController@index` |
| POST | `/api/admin/chauffeurs` | Session | `ChauffeurController@store` |
| GET | `/api/admin/chauffeurs/{id}` | Session | `ChauffeurController@show` |
| PUT | `/api/admin/chauffeurs/{id}` | Session | `ChauffeurController@updateByAdmin` |
| DELETE | `/api/admin/chauffeurs/{id}` | Session | `ChauffeurController@destroy` |
| GET | `/api/admin/chauffeurs/{id}/performance` | Session | `ChauffeurController@performance` |
| POST | `/api/admin/chauffeurs/{id}/courses/{course}/evaluation` | Session | `ChauffeurController@evaluate` |
| GET | `/api/admin/chauffeurs/{id}/courses` | Session | `ChauffeurController@courses` |
| GET | `/api/admin/chauffeurs/{id}/salaires` | Session | `SalaireChauffeurController@index` |
| POST | `/api/admin/chauffeurs/{id}/salaires` | Session | `SalaireChauffeurController@prepare` |
| POST | `/api/admin/chauffeurs/{id}/salaires/{salary}/payer` | Session | `SalaireChauffeurController@pay` |
| GET | `/api/admin/users` | Session | `UserController@index` |
| POST | `/api/admin/users/admin-agence` | Session | `UserController@storeAdminAgence` |
| POST | `/api/admin/users/admin-succursale` | Session | `UserController@storeAdminSuccursale` |
| POST | `/api/admin/users/dispatcher` | Session | `UserController@storeDispatcher` |
| GET | `/api/admin/users/{id}` | Session | `UserController@show` |
| PUT | `/api/admin/users/{id}` | Session | `UserController@update` |
| DELETE | `/api/admin/users/{id}` | Session | `UserController@destroy` |
| PUT | `/api/admin/users/{id}/toggle-status` | Session | `UserController@toggleStatus` |
| GET | `/api/agence` | Session | `AgenceController@getCurrentAgency` |
| PUT | `/api/agence/settings` | Session | `AgenceController@updateSettings` |
| GET | `/api/agences` | Session | `AgenceController@index` |
| POST | `/api/agences` | Session | `AgenceController@store` |
| GET | `/api/agences/{agence}` | Session | `AgenceController@show` |
| PUT / PATCH | `/api/agences/{agence}` | Session | `AgenceController@update` |
| DELETE | `/api/agences/{agence}` | Session | `AgenceController@destroy` |
| GET | `/api/agences/{id}/abonnement` | Session | `AbonnementController@summary` |
| POST | `/api/agences/{id}/renouveler` | Session | `AbonnementController@renew` |
| PUT | `/api/agences/{id}/toggle-status` | Session | `AgenceController@toggleStatus` |
| PUT | `/api/agences/{id}/update-plan` | Session | `AgenceController@updatePlan` |
| POST | `/api/chauffeur/complete-profile` | Session | `ChauffeurController@completeProfile` |
| GET | `/api/chauffeur/profile` | Session | `ChauffeurController@getMyProfile` |
| PUT | `/api/chauffeur/profile` | Session | `ChauffeurController@updateMyProfile` |
| GET | `/api/chauffeur/salaires` | Session | `SalaireChauffeurController@mine` |
| GET | `/api/chauffeurs/disponibles` | Session | `ChauffeurController@available` |
| GET | `/api/colis` | Session | `ColisController@index` |
| POST | `/api/colis` | Session | `ColisController@store` |
| GET | `/api/colis/{coli}` | Session | `ColisController@show` |
| PUT / PATCH | `/api/colis/{coli}` | Session | `ColisController@update` |
| DELETE | `/api/colis/{coli}` | Session | `ColisController@destroy` |
| GET | `/api/colis/{id}/reglements` | Session | `ColisController@payments` |
| POST | `/api/colis/{id}/reglements` | Session | `ColisController@pay` |
| POST | `/api/colis/{id}/reprise` | Session | `ColisController@openingBalance` |
| GET | `/api/colis/{id}/courses` | Session | `ColisController@trips` |
| POST | `/api/colis/{id}/code` | Session | `ColisController@renew` |
| GET | `/api/courses` | Session | `CourseControlleur@index` |
| POST | `/api/courses` | Session | `CourseControlleur@store` |
| POST | `/api/courses/clients` | Session | `CourseControlleur@createClient` |
| GET | `/api/courses/clients` | Session | `CourseControlleur@clients` |
| GET | `/api/courses/succursales` | Session | `CourseControlleur@branches` |
| GET | `/api/courses/{course}` | Session | `CourseControlleur@show` |
| PUT / PATCH | `/api/courses/{course}` | Session | `CourseControlleur@update` |
| DELETE | `/api/courses/{course}` | Session | `CourseControlleur@destroy` |
| POST | `/api/courses/{id}/colis` | Session | `CourseControlleur@attacherColis` |
| POST | `/api/courses/{id}/embarquement` | Session | `PassagerController@board` |
| GET | `/api/courses/{id}/positions` | Session | `PositionController@index` |
| POST | `/api/courses/{id}/positions` | Session | `PositionController@store` |
| POST | `/api/courses/{id}/signaler` | Session | `CourseControlleur@signal` |
| GET | `/api/dashboard` | Session | `Closure` |
| GET | `/api/dashboard/statistiques` | Session | `DashboardController@index` |
| GET | `/api/depenses` | Session | `DepenseController@index` |
| POST | `/api/depenses` | Session | `DepenseController@store` |
| GET | `/api/depenses/{depense}` | Session | `DepenseController@show` |
| POST | `/api/depenses/{id}/annuler` | Session | `DepenseController@annuler` |
| GET | `/api/agences/{id}/documents` | Session | `CommercialDocumentController@index` |
| POST | `/api/agences/{id}/documents` | Session | `CommercialDocumentController@save` |
| POST | `/api/agences/{id}/documents/apercu` | Session | `CommercialDocumentController@preview` |
| GET | `/api/agences/{id}/conditions` | Session | `SalesRulesController@index` |
| POST | `/api/agences/{id}/conditions` | Session | `SalesRulesController@save` |
| GET | `/api/agences/{id}/identite` | Session | `DocumentController@identity` |
| POST | `/api/agences/{id}/identite` | Session | `DocumentController@saveIdentity` |
| POST | `/api/documents/logo/{id}` | Session | `DocumentController@logo` |
| GET | `/api/documents/{type}/{id?}` | Session | `DocumentController@download` |
| GET | `/api/finances/affectations` | Session | `ProfitController@options` |
| GET | `/api/finances/caisse` | Session | `CashController@index` |
| GET | `/api/finances/caisse/chauffeurs` | Session | `CashController@driverAccounts` |
| POST | `/api/finances/caisse/chauffeurs` | Session | `CashController@payDriver` |
| GET | `/api/finances/caisse/transferts` | Session | `CashController@transfers` |
| POST | `/api/finances/caisse/transferts` | Session | `CashController@transfer` |
| POST | `/api/finances/caisse/transferts/{id}` | Session | `CashController@decide` |
| GET | `/api/finances/caisse/historique` | Session | `CashController@history` |
| POST | `/api/finances/caisse` | Session | `CashController@change` |
| GET | `/api/finances/rapport` | Session | `TransactionFinanceController@rapport` |
| GET | `/api/finances/echeances` | Session | `CashController@dues` |
| POST | `/api/finances/echeances` | Session | `CashController@newDebt` |
| POST | `/api/finances/echeances/{id}/payer` | Session | `CashController@payDebt` |
| GET | `/api/finances/controle` | Session | `ControlController@index` |
| POST | `/api/finances/controle/plafonds` | Session | `ControlController@limit` |
| POST | `/api/finances/controle/{id}` | Session | `ControlController@decide` |
| GET | `/api/finances/budgets` | Session | `BudgetController@index` |
| POST | `/api/finances/budgets` | Session | `BudgetController@save` |
| GET | `/api/finances/fidelite` | Session | `ProfitController@loyalty` |
| GET | `/api/finances/rentabilite` | Session | `ProfitController@index` |
| GET | `/api/flotte` | Session | `PositionController@fleet` |
| GET | `/api/itineraries` | Session | `ItineraryController@index` |
| POST | `/api/itineraries` | Session | `ItineraryController@store` |
| GET | `/api/itineraries/{itinerary}` | Session | `ItineraryController@show` |
| PUT / PATCH | `/api/itineraries/{itinerary}` | Session | `ItineraryController@update` |
| DELETE | `/api/itineraries/{itinerary}` | Session | `ItineraryController@destroy` |
| POST | `/api/mot-de-passe/code` | Public | `RecoveryController@send` |
| POST | `/api/mot-de-passe/reinitialiser` | Public | `RecoveryController@reset` |
| POST | `/api/public/verification` | Public | `PublicVerificationController` |
| POST | `/api/login` | Public | `AuthController@login` |
| POST | `/api/logout` | Session | `AuthController@logout` |
| GET | `/api/me` | Session | `AuthController@me` |
| GET | `/api/notifications/push` | Session | `NotificationController@settings` |
| PUT | `/api/notifications/push` | Session | `NotificationController@preferences` |
| PUT | `/api/notifications/push/appareil` | Session | `NotificationController@registerDevice` |
| DELETE | `/api/notifications/push/appareil` | Session | `NotificationController@removeDevice` |
| GET | `/api/notifications/{id}` | Session | `NotificationController@show` |
| GET | `/api/notifications` | Session | `NotificationController@index` |
| GET | `/api/notifications/compteur` | Session | `NotificationController@count` |
| POST | `/api/notifications/marquer-lue/{id}` | Session | `NotificationController@read` |
| POST | `/api/notifications/lire-selection` | Session | `NotificationController@readSelection` |
| POST | `/api/notifications/tout-lire` | Session | `NotificationController@readAll` |
| GET | `/api/passagers` | Session | `PassagerController@index` |
| POST | `/api/passagers` | Session | `PassagerController@store` |
| POST | `/api/passagers/{id}/billet` | Session | `PassagerController@issue` |
| GET | `/api/passagers/{id}/reglements` | Session | `PassagerController@payments` |
| POST | `/api/passagers/{id}/reglements` | Session | `PassagerController@pay` |
| GET | `/api/passagers/{passager}` | Session | `PassagerController@show` |
| PUT / PATCH | `/api/passagers/{passager}` | Session | `PassagerController@update` |
| DELETE | `/api/passagers/{passager}` | Session | `PassagerController@destroy` |
| POST | `/api/register-agence/code` | Public | `AgenceController@registrationCode` |
| POST | `/api/register-agence` | Public | `AgenceController@registerFull` |
| POST | `/api/shipping/webhooks/{provider}` | Prestataire | `WebhookController@handle` |
| GET | `/api/succursales` | Session | `SuccursaleController@index` |
| POST | `/api/succursales` | Session | `SuccursaleController@store` |
| GET | `/api/succursales/responsables` | Session | `SuccursaleController@managers` |
| GET | `/api/succursales/{succursale}` | Session | `SuccursaleController@show` |
| PUT / PATCH | `/api/succursales/{succursale}` | Session | `SuccursaleController@update` |
| DELETE | `/api/succursales/{succursale}` | Session | `SuccursaleController@destroy` |
| GET | `/api/support` | Session | `TicketSupportController@index` |
| POST | `/api/support` | Session | `TicketSupportController@store` |
| GET | `/api/support/{id}` | Session | `TicketSupportController@show` |
| PATCH | `/api/support/{id}` | Session | `TicketSupportController@update` |
| POST | `/api/support/{id}/messages` | Session | `TicketSupportController@reply` |
| POST | `/api/voyageur/inscription` | Public | `TravellerController@register` |
| POST | `/api/voyageur/connexion` | Public | `TravellerController@login` |
| GET | `/api/voyageur/profil` | Voyageur | `TravellerController@profile` |
| PUT | `/api/voyageur/mot-de-passe` | Voyageur | `TravellerController@password` |
| PUT | `/api/voyageur/profil` | Voyageur | `TravellerController@update` |
| POST | `/api/voyageur/deconnexion` | Voyageur | `TravellerController@logout` |
| GET | `/api/voyageur/voyages/{id}/sieges` | Voyageur | `TravellerController@seatMap` |
| GET | `/api/voyageur/reservations/{id}/billets/{person}` | Voyageur | `TravellerController@ticket` |
| GET | `/api/voyageur/reservations/{id}/recompenses` | Voyageur | `TravellerController@reward` |
| POST | `/api/voyageur/reservations/{id}/recompenses` | Voyageur | `TravellerController@reward` |
| GET | `/api/voyageur/reservations` | Voyageur | `TravellerController@index` |
| POST | `/api/voyageur/reservations` | Voyageur | `TravellerController@store` |
| DELETE | `/api/voyageur/reservations/{id}` | Voyageur | `TravellerController@cancel` |
| GET | `/api/agences/{id}/fidelite` | Session | `LoyaltyController@show` |
| PUT | `/api/agences/{id}/fidelite` | Session | `LoyaltyController@save` |
| GET | `/api/agences/{id}/fidelite/statistiques` | Session | `LoyaltyController@stats` |
| GET | `/api/agences/{id}/fidelite/recompenses` | Session | `LoyaltyController@rewards` |
| POST | `/api/agences/{id}/fidelite/recompenses` | Session | `LoyaltyController@saveReward` |
| PUT | `/api/agences/{id}/fidelite/recompenses/{reward}` | Session | `LoyaltyController@saveReward` |
| GET | `/api/voyageur/fidelite/alertes` | Voyageur | `LoyaltyController@alerts` |
| PATCH | `/api/voyageur/fidelite/alertes` | Voyageur | `LoyaltyController@updateAlerts` |
| GET | `/api/voyageur/fidelite` | Voyageur | `LoyaltyController@wallet` |
| GET | `/api/voyageur/nouveautes` | Voyageur | `AgencyDirectoryController@departures` |
| GET | `/api/voyageur/historique` | Voyageur | `AgencyDirectoryController@history` |
| POST | `/api/voyageur/historique/{id}/avis` | Voyageur | `AgencyDirectoryController@review` |
| GET | `/api/agences/{id}/avis` | Session | `AgencyDirectoryController@reviews` |
| GET | `/api/annuaire` | Public | `AgencyDirectoryController@index` |
| GET | `/api/annuaire/{id}` | Public | `AgencyDirectoryController@show` |
| GET | `/api/voyageur/favoris` | Voyageur | `AgencyDirectoryController@favorites` |
| PUT | `/api/voyageur/favoris/{id}` | Voyageur | `AgencyDirectoryController@favorite` |
| GET | `/api/voyages` | Public | `PublicTripController` |
| GET | `/api/test` | Public | `Closure` |
| GET | `/api/transactions-finances` | Session | `TransactionFinanceController@index` |
| POST | `/api/transactions-finances` | Session | `TransactionFinanceController@store` |
| POST | `/api/transactions-finances/{id}/annuler` | Session | `TransactionFinanceController@annuler` |
| GET | `/api/transactions-finances/{transactions_finance}` | Session | `TransactionFinanceController@show` |
| PUT | `/api/user/change-password` | Session | `UserController@changePassword` |
| GET | `/api/vehicules` | Session | `VehiculeController@index` |
| POST | `/api/vehicules` | Session | `VehiculeController@store` |
| GET | `/api/vehicules/disponibles` | Session | `VehiculeController@getDisponibles` |
| GET | `/api/vehicules/en-mission` | Session | `VehiculeController@getEnMission` |
| GET | `/api/vehicules/maintenance` | Session | `VehiculeController@getEnMaintenance` |
| GET | `/api/vehicules/{vehicule}` | Session | `VehiculeController@show` |
| PUT / PATCH | `/api/vehicules/{vehicule}` | Session | `VehiculeController@update` |
| DELETE | `/api/vehicules/{vehicule}` | Session | `VehiculeController@destroy` |
| GET | `/api/vehicules/{vehicule}/alertes` | Session | `VehiculeController@alertes` |
| PUT | `/api/vehicules/{vehicule}/assigner` | Session | `VehiculeController@assignerCourse` |
| PUT | `/api/vehicules/{vehicule}/plan-sieges` | Session | `VehiculeController@seatPlan` |
| PUT | `/api/vehicules/{vehicule}/kilometrage` | Session | `VehiculeController@updateKilometrage` |
| PUT | `/api/vehicules/{vehicule}/liberer` | Session | `VehiculeController@liberer` |
| PUT | `/api/vehicules/{vehicule}/maintenance` | Session | `VehiculeController@mettreMaintenance` |
| POST | `/api/vehicules/{vehicule}/maintenances` | Session | `VehiculeController@recordMaintenance` |
| GET | `/api/vehicules/{vehicule}/maintenances` | Session | `VehiculeController@maintenances` |
| PUT | `/api/vehicules/{vehicule}/remettre-service` | Session | `VehiculeController@remettreEnService` |

## Récupération de compte sans connexion

Choisir `espace` selon l’écran de connexion. Utiliser `professionnel` pour superAdmin, adminAgence, adminSuccursale, dispatcher et chauffeur, ou `voyageur` pour le compte personnel. Une même adresse peut correspondre aux deux espaces.

1. Envoyer `email` et `espace` sans jeton à `POST /mot-de-passe/code`. Réponse 202 identique même pour une adresse inconnue. L’envoi est différé à la fin de la requête. Attendre 60 secondes avant un nouvel envoi. La limite est de six demandes par IP en dix minutes.
2. Envoyer les mêmes champs avec `code` (chaîne de six chiffres), `password` et `password_confirmation` à `POST /mot-de-passe/reinitialiser`. Le mot de passe doit contenir au moins huit caractères et au plus 72 octets. Le dernier code expire après dix minutes ou cinq essais incorrects. Limite de douze requêtes par IP en dix minutes.
3. Après une réponse 204, revenir à la connexion. Tous les jetons du compte ciblé sont révoqués. Aucun changement de rôle ni réactivation de compte. Afficher les erreurs 422 de validation et respecter le délai en cas de réponse 429.

Utiliser un cache partagé persistant et un transport e-mail opérationnel. Ne jamais enregistrer le code ou le mot de passe dans les traces du client.

## Suivi de colis et contrôle public des références

`POST /public/verification` accepte sans authentification un objet JSON tel que `{"reference":"MOT-123456ABCDEF"}` ou `{"reference":"MTK-1234567890ABCDEF"}`. Transmettre la référence complète dans le corps de la requête. Ne pas placer les références dans une URL, un historique, un outil analytique ou un journal. Limite de 20 consultations par minute et par IP. Réponse 200 non mise en cache, 422 si format invalide, 404 si référence inconnue, 429 si limite atteinte.

- Le champ `type` vaut `colis` ou `billet`. Les champs communs sont `etat`, `agence`, `depart`, `arrivee`. Les valeurs géographiques peuvent être nulles avant affectation.
- Colis préfixé MOT- suivi de 12 chiffres hexadécimaux. Les champs supplémentaires sont `guichet`, `adresse`, `enregistre_le` et `recu_le`. Le parcours normal passe par `enregistre`, `affecte`, `en_transit`, `disponible`, `remise_validee` et `recupere`. Seule la réception confirmée rend le colis disponible au retrait. Le QR du bordereau contient uniquement la référence. Le code de retrait reste réservé au guichet.
- Billet préfixé MTK- suivi de 16 chiffres hexadécimaux. Les champs supplémentaires sont `siege` et `depart_le`. Les états sont `valide`, `utilise`, `annule`, `clos` ou `indisponible`. La consultation porte sur un seul passager, sans confirmer son paiement ni enregistrer son embarquement. Pour les deux types, orienter vers l’agence en cas de statut `indisponible`.

## Intelligence financière et rentabilité — règlements des colis

La phase A suit les mouvements de caisse par guichet. Les tarifs `prix` sont exprimés en unités monétaires. Les règlements, les soldes et la caisse utilisent des centimes entiers (CDF ou USD), sans conversion. Le paiement Mobile Money est saisi après vérification externe. Aucun transfert n’est déclenché.

### Enregistrement

Sur `POST /colis`, préciser `payeur`. Pour `destinataire` (défaut), omettre `encaissement`. Pour `expediteur`, enregistrer le montant intégral au départ. Pour `partage`, saisir un acompte strictement compris entre zéro et le prix. Un tarif nul ne génère aucun règlement. Exemple de champs supplémentaires pour un colis de 50 000 CDF dont 20 000 CDF reçus au départ.

```json
{"payeur":"partage","encaissement":{"centimes":2000000,"mode":"especes"}}
```

La création du colis et du premier règlement est atomique. Utiliser une référence de dépôt unique et la conserver après une panne réseau. En cas de conflit, vérifier le colis avant de recommencer. Le solde dû est le tarif en centimes moins `paye_centimes`. Le serveur contrôle le solde avant la validation du code de remise et avant le retrait.

### Guichet

- `GET /colis/{id}/reglements` retourne `data` (mouvements récents en premier), `paye_centimes` (montant net) et `reprise` (montant antérieur éventuel).
- `POST /colis/{id}/reglements` enregistre un paiement ou un remboursement. Reprendre la même référence pour une nouvelle tentative identique. Transmettre le montant net connu dans `paye_avant`. Une référence réutilisée différemment ou un montant obsolète entraîne une réponse 409. Exemple de solde au guichet d’arrivée.

```json
{"reference":"colis-solde-42","nature":"paiement","mode":"especes","devise":"CDF","centimes":3000000,"paye_avant":2000000}
```

Les modes sont `especes`, `carte_bancaire`, `m_pesa`, `orange_money` et `airtel_money`. Le guichet est celui du départ jusqu’à réception, puis celui de l’arrivée. Un paiement à la charge du destinataire nécessite la réception confirmée. Pour `remboursement`, fournir un `motif`. Les remboursements sont réservés aux administrateurs dans la limite du net du guichet actif avant remise. Aucun mouvement après retrait ni sur une caisse clôturée. Le reçu individuel est disponible par une requête GET sur `/documents/recu-colis/{id}` avec l’identifiant du règlement.

### Historique et caisse

Un `payeur` nul identifie un ancien envoi. Avant retrait d’un ancien colis payant, un administrateur vérifie le registre et appelle une seule fois `POST /colis/{id}/reprise` avec `centimes`, `devise` et `justificatif`. Cette opération renseigne le solde antérieur sans affecter la caisse du jour. Les colis déjà retirés sont exclus.

Le rapport de caisse renvoie aussi `colis` et `colis_rembourses`. Net = billets − remboursements des billets + colis − remboursements des colis + autres entrées − dépenses. Seuls les mouvements en espèces affectent les espèces attendues. La part agence automatique des courses ayant des colis suivis est exclue des autres entrées de caisse. Le rapport financier de période conserve son calcul de répartition par course.

## Intelligence financière et rentabilité — phase B

Le détail `GET /courses/{id}` fournit `data.bilan_actuel` aux gestionnaires autorisés. Le chauffeur ne reçoit aucun bilan. Les courses annulées sont exclues. Pour les nouvelles clôtures, `data.bilan_cloture` conserve la situation à l’arrivée, avec `date`, `agent_id` et `motif`. Une ancienne course peut ne présenter que le bilan actuel.

Les montants des bilans sont en centimes. `devises.CDF` et `devises.USD` sont indépendants. Les réservations en attente sont exclues et leurs sièges comptés dans `en_attente`. Les dossiers annulés ou expirés sont exclus.

| Champ | Calcul |
| --- | --- |
| attendu | Valeur des billets émis + tarifs des colis + anciens paiements directs |
| paye | Règlements nets des billets et colis + paiements directs. La reprise antérieure est déjà incluse. |
| reste | Soldes connus des billets et des colis. Les anciens colis à vérifier figurent dans inconnu et a_verifier. |
| ecart_cdf | Prix retenu moins tarifs en CDF. Nul au sens JSON en l’absence de tarifs CDF. |

Avant confirmation, recharger le détail. Envoyer à `PUT /courses/{id}` le statut `termine`, `version_bilan` copié depuis `bilan_actuel.version` et `part_confirmee` en unités CDF (champ `montant_agence`). Si `justifier` est vrai, ajouter `motif_ecart` de 5 à 255 caractères. La justification couvre un prix différent, une devise USD ou un ancien colis à vérifier. Pour corriger le prix, le gestionnaire de départ modifie d’abord `PrixReel`, puis recharge le détail. La clôture reste possible si des sommes doivent encore être perçues à destination.

Si `ventilation` est vrai, la part agence est une écriture de répartition hors caisse avec `mode_paiement_Enum` nul. Omettre `mode_paiement`. Pour une course sans mouvements suivis, conserver la confirmation du règlement et son mode de paiement. Une version absente ou périmée pour un bilan suivi ou à justifier entraîne une réponse 409. Présenter le bilan à jour avant toute nouvelle tentative. Une justification manquante donne une réponse 422.

## Intelligence financière et rentabilité — phase C

La caisse suit les transferts physiques d’espèces au sein d’une agence. Toutes les sommes sont en centimes entiers, séparées par devise. Le siège est représenté par une destination nulle. Aucun transfert bancaire ou Mobile Money n’est exécuté.

### Lire les transferts

`GET /finances/caisse/transferts` reprend les paramètres de caisse `Idagence`, `Idsuccursale`, `jour` (date de Lubumbashi) et `devise` (CDF ou USD). Le super administrateur précise l’agence. Un administrateur de succursale reste limité à son guichet. Utiliser `filtre=actifs` ou `filtre=historique`, puis `page` pour les pages de 15 lignes dans `data`.

Le jour sélectionné sert au solde du guichet dans `caisse`. Les transferts ouverts restent visibles sur plusieurs jours. `a_reverser` totalise les demandes non expédiées, `en_transit` les envois et retours attendus et `recu_siege` les réceptions cumulées du siège sur le périmètre. Le cumul ne tient pas compte de dépenses ultérieures du siège. Les clés `agents`, `succursales` et `par_origine` complètent la liste.

### Créer une demande ou un envoi

`POST /finances/caisse/transferts` exige la date courante, une référence stable de 8 à 64 caractères, un motif et un montant positif. Exemple d’envoi direct entre deux caisses.

```json
{"Idagence":2,"Idsuccursale":8,"destination":12,"jour":"2026-12-23","devise":"CDF","action":"envoyer","reference":"fonds-0001","motif":"Besoin de monnaie","centimes":5000000}
```

Pour demander un reversement, l’agence sélectionne la succursale d’origine, utilise `action=demander` et omet la destination. Une demande ne débite aucune caisse. Pour un envoi spontané au siège, la succursale utilise `action=envoyer` sans destination. Traiter toute demande existante avant un envoi spontané. Réutiliser la référence uniquement pour répéter une requête identique.

### Traiter un transfert

`POST /finances/caisse/transferts/{id}` reprend les paramètres de caisse, la date courante, la devise, le montant intégral en centimes et l’action. Toute réception est effectuée par un agent différent de celui qui a expédié les fonds.

| Action | Transition | Effet |
| --- | --- | --- |
| envoyer | demande → envoye | Débit de la succursale d’origine |
| annuler | demande → annule | Annulation motivée par le siège, sans mouvement |
| confirmer | envoye → recu | Crédit du guichet destinataire ou confirmation du siège |
| refuser | envoye → refuse | Motif obligatoire, fonds toujours en transit |
| retour | refuse → retourne | Crédit de la caisse d’origine après retour physique |

Les opérations affectant une succursale nécessitent sa caisse ouverte dans la devise concernée. Une réception différée est portée au jour de sa confirmation. Chaque étape enregistre la date et l’agent et produit une notification interne de type `transfert`. Les refus et annulations exigent `motif`. Les erreurs 403, 409 et 422 indiquent respectivement un accès interdit, un conflit de caisse ou d’état et des données invalides.

Les champs `envoyes`, `recus` et `retours` apparaissent dans les rapports et les exports de clôture. Le mouvement net en espèces inclut les réceptions et les retours et déduit les envois. Aucune de ces opérations ne modifie le résultat commercial.

## Intelligence financière et rentabilité — phase D

Les administrateurs consultent un compte par chauffeur et succursale de départ. Les montants sont des centimes CDF. Utiliser le jour courant de Lubumbashi au format YYYY-MM-DD, la devise CDF, Idagence et Idsuccursale. Le serveur impose le périmètre du compte connecté.

GET `/api/finances/caisse/chauffeurs` renvoie data.chauffeurs. Avec Idchauffeur, data.bilan cumule toutes les courses terminées et data.historique liste les écritures par pages de dix (page, dates UTC). La marge estimée déduit des prix réels les parts chauffeur, commissions salariales et dépenses CDF non annulées de la succursale liées aux courses terminées. Elle exclut les frais généraux et le salaire fixe.

POST sur la même URL avec Idchauffeur, operation, centimes positifs, solde signé lu dans le bilan, motif de 3 à 255 caractères et reference unique de 8 à 64 caractères par succursale. Conserver la référence lors des reprises. Réponse 201 avec data.id. En cas de conflit 409, relire le solde et l’historique avant toute nouvelle opération.

| Opération | Effet sur le compte | Effet sur la caisse ouverte |
|---|---|---|
| versement | Réduit la part due | Sortie |
| deja_percu | Déduit une part déjà reçue, notamment avant migration | Aucun, caisse ouverte facultative |
| avance | Crée ou augmente une avance pour un adhérent sans part à verser | Sortie |
| restitution | Réduit l’avance restante | Entrée |

Le solde cumule les parts dues moins les versements, parts déjà perçues et avances, plus les restitutions. Les commissions salariales passent exclusivement par la paie. Vérifier l’historique antérieur au déploiement avant de payer. Aucun règlement ancien n’est déduit automatiquement.

## Pilotage financier — phase E

GET `/api/finances/rentabilite` conserve les groupes courses, vehicules, itineraires, succursales et le total. Devise obligatoire (CDF ou USD). Les filtres du bilan et les droits de l’administrateur s’appliquent à tous les indicateurs. Les montants sont en centimes et les écritures annulées sont exclues.

- mois contient mois (AAAA-MM), recettes, depenses et resultat, par ordre décroissant des mois avec écritures en heure de Lubumbashi. Les bornes du filtre peuvent produire des mois partiels.
- nombre_alertes compte les dépenses positives dont le montant atteint au moins deux fois la médiane du poste dans la sélection, dès cinq écritures positives. La médiane inclut la dépense évaluée. Le seuil utilise sa valeur exacte avant arrondi.
- alertes contient au maximum les dix plus gros montants détectés avec id, poste, montant, mediane arrondie au centime, effectif, libelle, course et jour.
- Le mobile retient les courses avec id non nul et resultat négatif pour les déficits. Le ratio résultat / recettes est affiché pour les recettes positives. Les recommandations et les alertes sont consultables dans le bilan sans envoi de notification.

Un résultat dépend des dates des écritures et des affectations. Les charges communes restent dans le total. Un déficit sur une sélection peut provenir d’une recette enregistrée hors période.

## Budgets mensuels — phase F

GET `/api/finances/budgets` avec mois (AAAA-MM), devise (CDF ou USD), Idagence et Idsuccursale. Depuis une notification de type budget, transmettre uniquement id égal à resource_id. Le serveur vérifie les droits dans les deux cas. Accès aux administrateurs de la succursale, de son agence et au super administrateur. Une sélection correspond à une seule succursale.

La réponse data contient les identifiants, succursale (nom), mois, devise, revision, total et postes. Chaque ligne donne prevu, depense, reste, projection et seuil (0, 80 ou 100). Les montants sont en centimes. Une révision à zéro indique un budget non défini. Les dépenses non annulées rattachées à la succursale sont comptées selon Date_Depense en heure de Lubumbashi, même pour les postes sans enveloppe. Les dépenses sans succursale restent hors de ces budgets. Les réparations relèvent de maintenance, les péages, missions et stationnements de autre.

POST `/api/finances/budgets` crée ou remplace toutes les enveloppes du mois courant ou futur. Transmettre les mêmes paramètres de périmètre, revision lue et postes avec six montants entiers positifs ou nuls, au moins un positif. Exemple de corps JSON

```json
{"Idagence":1,"Idsuccursale":2,"mois":"2027-01","devise":"CDF","revision":0,"postes":{"carburant":5000000,"maintenance":2000000,"salaire":10000000,"assurance":0,"taxe":0,"autre":1000000}}
```

Un conflit 409 indique une révision périmée ou un mois passé. Relire le budget avant de modifier. Le total prévu est la somme des enveloppes. La projection du mois courant multiplie les dépenses cumulées par le nombre de jours du mois divisé par le numéro du jour actuel. Les autres mois renvoient null.

Les alertes sont informatives. Une écriture ou une révision peut faire franchir un seuil au total ou sur une enveloppe positive. Les seuils franchis ensemble sont regroupés dans une notification aux administrateurs actifs de l’agence et de la succursale concernée, auteur inclus. Un passage direct à 100 % signale uniquement ce seuil. Une baisse réarme les seuils supérieurs. Le filtre de notifications et les préférences push acceptent budget.

## Créances et dettes — phase G

Les administrateurs utilisent `/api/finances/echeances` avec jour (date du jour à Lubumbashi au format AAAA-MM-JJ), devise (CDF ou USD), Idagence (obligatoire pour le super administrateur) et Idsuccursale (obligatoire en écriture, imposée pour le compte local). Tous les montants de cette API sont en centimes.

GET accepte page, q (nom, référence ou nom de course), date (jour d’échéance) et filtre parmi tous, billet, colis, fournisseur, retard, solde. La réponse data contient a_recevoir, a_payer et retards calculés avant le filtre par type, ainsi que lignes paginées par 12. Le filtre solde liste les factures fournisseurs réglées. Le reste vaut montant moins paye.

Les billets émis non annulés sont regroupés par réservation et suivis au jour de départ confirmé ou prévu. Les colis avec payeur connu sont rattachés à la succursale de réception dès réception, sinon à celle du départ. Leur échéance reste nulle. Pour les encaissements, utiliser les API de règlement des billets et des colis. Le filtre retard retient les échéances antérieures à la journée locale, encore impayées.

POST enregistre la somme restant à régler au fournisseur. Fournir fournisseur, facture (unique pour ce fournisseur dans l’agence), categorie parmi carburant, maintenance, taxe, assurance, autre, centimes et echeance (AAAA-MM-JJ). La création renvoie data.id sans écriture de caisse.

POST `/api/finances/echeances/{id}/payer` attend reference de 8 à 32 caractères stable lors des reprises, centimes et reste lu avant paiement. Le règlement partiel ou total nécessite une caisse ouverte avec des espèces suffisantes. Il crée une dépense liée et renvoie data.IdDepense et data.reste. Une annulation via le journal des dépenses rétablit le montant dû. Sur conflit 409, recharger les données avant de réessayer.

La commande `php artisan finances:retards` est planifiée à 08 h 15 à Lubumbashi. Le planificateur Laravel doit fonctionner. Une alerte interne de type echeance par jour, succursale, devise et administrateur concerné regroupe les retards. resource_id identifie la succursale. Les préférences push et le filtre des notifications acceptent echeance.

## Contrôle financier — phase H

GET `/api/finances/controle` reçoit devise (CDF ou USD), Idagence (obligatoire pour le super administrateur), vue et page. data.central indique si l’administrateur peut décider. data.lignes contient 15 éléments par page. Les responsables de succursale sont limités à leur succursale. Les administrateurs centraux voient leur agence entière.

| vue | Contenu |
|---|---|
| journal | Écritures et décisions depuis la migration, horodatage UTC, agent et motif disponible |
| alertes | Doublons possibles détectés lors de la saisie, même agent, succursale, devise, date, libellé et montant |
| attente | Demandes non comptabilisées, id de demande utilisé pour la décision |
| plafonds | Responsables de succursale et chauffeurs actifs, réservé au niveau central |

POST `/api/finances/controle/plafonds` reçoit Idagence, devise, agent (id utilisateur), avant (ancienne limite ou null), centimes (entier positif ou nul, null pour retirer) et motif de 3 à 255 caractères. Un conflit de version renvoie 409. Aucune limite par défaut. Le plafond porte sur chaque opération séparément. Zéro soumet toute dépense manuelle à validation. Les paiements fournisseurs dépassant la limite sont bloqués pour ce responsable. Le siège peut les effectuer directement. Les écritures automatiques, transferts, avances et paies suivent leurs circuits existants.

POST `/api/depenses` conserve son comportement sous le plafond ou à égalité. En cas de dépassement il répond HTTP 202 avec data.etat égal à attente et data.demande. Le client doit conserver la même reference_saisie pour les reprises et ne pas présenter un 202 comme un paiement. La dépense ne touche ni caisse ni budget avant décision.

POST `/api/finances/controle/{id}` reçoit Idagence, devise, decision (approuve ou refuse) et motif (3 à 255 caractères). Seul un autre administrateur central autorisé peut décider. La validation conserve la date et le saisisseur initiaux. Une journée clôturée empêche la validation. Une décision déjà prise renvoie 409. Le type de notification controle est disponible dans les préférences et les filtres.

Les alertes de doublon sont des indications historiques et ne bloquent aucune opération. Les établissements doivent vérifier les justificatifs avant toute annulation. Le journal contient aussi les ouvertures et clôtures de caisse, les règlements des billets, colis et chauffeurs, les transferts, les créations de factures, les révisions de budget et les changements de plafond. Les lignes d’audit ne doivent pas être additionnées comme des recettes ou des dépenses.

## Identité visuelle — phase I

GET `/api/agences/{id}/identite` renvoie data.Idagence, nom, couleur_primaire (#RRGGBB), logo (URI de données PNG ou null) et version. Lecture autorisée pour les équipes de leur propre agence et pour le super administrateur. L’application publique conserve la marque Motoka. Isoler le cache par agence et le vider à la déconnexion.

POST sur cette même URL en multipart/form-data pour les administrateurs d’agence et le super administrateur. Envoyer couleur_primaire et la version reçue. Le champ logo facultatif reçoit un PNG ou JPEG de 2 Mo maximum et 2 400 pixels maximum par côté. Sans fichier, le logo reste inchangé, sauf si retirer_logo vaut 1. Les deux options sont exclusives. La réponse contient l’identité actualisée. Sur conflit 409, recharger avant de publier.

Le logo est converti en PNG de 480 pixels maximum sur fond blanc. L’ancien POST /api/documents/logo/{id} reste disponible et partage le même fichier. Les documents utilisent la couleur enregistrée. Pour les boutons mobiles, la luminosité est ajustée selon le mode sans écraser le code enregistré.

## Documents commerciaux — phase J

Les trois routes de configuration sont réservées au super administrateur et à l’administrateur de l’agence concernée. Les droits de téléchargement des documents réels restent inchangés.

GET `/api/agences/{id}/documents` fournit data.nom, data.contact, data.version, data.textes et data.limites. Les limites sont exprimées en caractères par champ. Les textes restent sur une ligne à la saisie et sont échappés dans les modèles PDF.

POST `/api/agences/{id}/documents` publie tous les champs ensemble. Exemple de première publication

```json
{
  "version": 0,
  "textes": {
    "entete": "Beni · Butembo · Goma",
    "coordonnees": "",
    "mention": "Service clientèle disponible au guichet",
    "merci": "Merci de votre confiance.",
    "pied": "Agence de Beni",
    "billet": "Présentez votre billet à l’embarquement.",
    "recu": "Conservez votre reçu.",
    "colis": "Présentez la référence au retrait."
  }
}
```

Un champ vide masque son texte. Si coordonnees est vide, les coordonnées de l’agence sont utilisées. Renvoyer la version lue pour chaque publication. Une modification concurrente provoque une réponse 409 et nécessite une nouvelle lecture.

POST `/api/agences/{id}/documents/apercu` reçoit textes et type (billet, recu, recu-colis ou colis). Lire la réponse application/pdf en binaire. Ce spécimen sans QR valide utilise des données fictives et l’identité visuelle publiée. Il ne modifie aucune donnée. La consigne recu est commune aux reçus des billets et colis.

Les textes publiés s’appliquent aux prochaines générations, y compris les rééditions et les billets téléchargés par les voyageurs. Les PDF déjà téléchargés, les manifestes, les rapports financiers et les fichiers Excel ne reçoivent pas les mentions commerciales.

## Règles commerciales — phase K

GET et POST `/api/agences/{id}/conditions` sont réservés à l’administrateur de cette agence et au super administrateur. GET renvoie data. Pour publier, envoyer tous les champs de data, y compris la version lue. Exemple de première publication

```json
{
  "version": 0, "reservation": 45, "acompte": 30,
  "embarquement": 10, "annulation": 60, "modification": 120,
  "poids_colis": 25, "bagages": "Un sac par voyageur",
  "colis": "Emballage fermé", "report": "Contacter le guichet de départ"
}
```

- reservation est une durée maximale en minutes après la réservation en ligne (1 à 43 200 ou null). Le guichet ferme à la première échéance entre cette durée, la marge de la course et la fermeture d’embarquement.
- acompte est le pourcentage minimum du tarif de groupe à recevoir en espèces au guichet pour émettre les billets en ligne (1 à 100, défaut 100). Arrondir au centime supérieur. Le guichet peut encaisser davantage sans excéder le total. Le solde suit les règlements ordinaires.
- embarquement, annulation et modification sont des minutes avant le départ prévu. La limite est exclusive. Zéro fixe le seuil au départ. Null conserve les contrôles habituels. Maximum de 1 440 pour l’embarquement et 43 200 pour les deux autres. La modification concerne les dossiers modifiables au guichet. Le délai d’annulation couvre aussi les remboursements demandés par le client.
- poids_colis est une limite par colis en kg (0,1 à 999 999, deux décimales, ou null). bagages, colis et report sont des consignes de 300 caractères maximum chacune. Les demandes de report sont traitées par l’agence, sans transfert automatique des sièges.

Avant la confirmation, GET `/api/voyageur/voyages/{id}/sieges` fournit conditions et limite_guichet. Afficher les conditions, puis envoyer conditions.version dans version_conditions sur POST `/api/voyageur/reservations`. En cas de changement (409), recharger les sièges et demander une nouvelle confirmation. Les anciens clients sans version ne peuvent réserver que si la version vaut zéro. L’échéance renvoyée à la création fait foi. Les réservations gardent leurs propres conditions, disponibles dans conditions côté voyageur et conditions_vente côté équipe. Les dossiers antérieurs sans conditions conservent le fonctionnement historique.

Pour supprimer un départ à l’initiative de l’agence après la limite client, seuls adminAgence et superAdmin peuvent envoyer annulation_agence à true avec nature remboursement et motif de 3 à 220 caractères sur POST `/api/passagers/{id}/reglements`. Cette exception exige une course en attente sans départ signalé ni confirmé et un dossier sans embarquement. Elle est journalisée. Après remboursement, annuler séparément la course.

## Phase L — Annuaire des agences

Depuis **Voyageur → Agences de transport**, recherchez une agence ou une ville, consultez les trajets, les conditions et les départs, puis sélectionnez une course pour réserver. Les favoris sont liés au compte voyageur. Une agence sans départ public à venir disparaît temporairement de l’annuaire et de la liste des favoris, sans effacer la préférence.

Dans **Plus → Identité de l’agence**, l’administrateur peut renseigner une présentation publique et autoriser la diffusion du logo. Après remplacement, vérifier le choix de visibilité avant de confirmer. La couleur de l’agence s’applique à sa fiche. Le reste de l’espace public conserve la marque Motoka.

- `GET /api/annuaire?q=Beni&page=1` renvoie 12 agences par page. La recherche porte sur le nom et les villes desservies.
- `GET /api/annuaire/{id}` ajoute les conditions, le logo PNG en URI de données ou null et jusqu’à 12 trajets distincts. Une agence hors annuaire renvoie 404. Utiliser `GET /api/voyages?agence=42` pour paginer les départs de cette agence.
- Avec le jeton voyageur, `GET /api/voyageur/favoris` renvoie les identifiants. Ajouter `?liste=1&q=Beni&page=1` pour obtenir les fiches paginées. Envoyer `{"favori":true}` ou `{"favori":false}` à `PUT /api/voyageur/favoris/{id}` pour définir la préférence.
- L’identité accepte aussi `presentation_publique` (400 caractères maximum) et `logo_public` (booléen). Lors du remplacement du logo, transmettre explicitement son autorisation de publication. Conserver la nouvelle version pour la prochaine modification.

## Phase M — Fidélisation et avis

Appliquer la migration `2026_12_26_000019_agency_reviews` avec `php artisan migrate` avant la mise à jour mobile.

- **Voyageur → Mes voyages → Voyages terminés** permet de filtrer par agence et de donner une note de 1 à 5 avec un commentaire facultatif de 400 caractères maximum. Le compte qui a réservé peut envoyer un seul avis par course terminée, si au moins un billet de sa réservation active a été contrôlé.
- **Voyageur → Alertes** affiche jusqu’à dix départs encore publics, publiés ou republiés depuis l’ajout aux favoris. Actualisation chaque minute dans l’espace voyageur ouvert. Le compteur indique les alertes disponibles, y compris celles déjà consultées. Aucune notification système en arrière-plan pour ces départs.
- **Plus → Identité de l’agence → Satisfaction des voyageurs** affiche la moyenne, le nombre d’avis et les commentaires par pages de dix pour l’administrateur de l’agence et le super administrateur. Les coordonnées et les identifiants des voyageurs sont exclus de la réponse.

- `GET /api/voyageur/nouveautes` renvoie dans `data` les champs id (agence), agence, course (identifiant), depart, arrivee et date (ISO UTC).
- `GET /api/voyageur/historique?agence=42&page=1` accepte les deux paramètres facultatifs. La liste `agences` permet de construire les filtres. Chaque voyage de `data` contient id (course), agence, course (nom), date et note (null si aucun avis).
- `POST /api/voyageur/historique/{id}/avis` attend par exemple `{"note":4,"commentaire":"Accueil agréable"}`. Réponses 204 après enregistrement, 403 si le voyage ne remplit pas les critères, 409 en cas de doublon et 422 pour une saisie invalide.
- `GET /api/agences/{id}/avis?page=1` renvoie moyenne (null sans avis), total, last_page et data (id, note, commentaire, created_at).

## Phase N1 à N3 — Fidélité par agence

Appliquer la migration `2026_12_26_000020_agency_loyalty` avec `php artisan migrate` avant le déploiement.

- **Plus → Fidélité voyageurs** permet au super administrateur et à l’administrateur de l’agence de configurer les crédits. Programme initialement désactivé. Les réglages proposés sont 10 points par voyage et une validité de 12 mois.
- À la confirmation de l’arrivée, le compte voyageur qui a réservé reçoit un crédit par course si au moins un billet de sa réservation non annulée est payant, intégralement payé et contrôlé. Les réservations de groupe donnent un seul crédit. Aucun rattrapage pour les courses déjà clôturées.
- **Espace voyageur → Profil → Ma fidélité** présente les soldes par agence et l’historique paginé. La désactivation suspend les crédits futurs. Chaque crédit garde sa date d’expiration initiale et reste dans l’historique après expiration.
- Le cumul et la consultation des points sont complétés par les règles de la phase N5.

Lire `GET /api/agences/{id}/fidelite`, puis envoyer par exemple `{"actif":true,"points":10,"mois":12,"version":0}` en PUT sur le même chemin. Les points sont compris entre 1 et 1 000 et la durée entre 0 et 60 mois (0 signifie sans expiration). Utiliser la version renvoyée pour la prochaine écriture. En cas de conflit 409, recharger la configuration.

`GET /api/voyageur/fidelite?agence=42&page=1` utilise le jeton voyageur. Les deux paramètres sont facultatifs. La réponse contient cartes (id, nom, solde), agence sélectionnée et data (10 mouvements par page avec id, course, points, credite_le, expire_le et expire). Dates au format ISO UTC.

## N4 — Catalogue des récompenses

Appliquer la migration `2026_12_26_000021_loyalty_rewards` avec `php artisan migrate` avant le déploiement mobile.

Dans **Plus → Fidélité voyageurs → Catalogue des récompenses**, choisir **Ajouter une récompense** ou toucher une offre pour la modifier. Définir un nom, un avantage et un seuil de points. La visibilité est désactivée par défaut. Pour retirer une offre du catalogue voyageur, désactiver sa visibilité et enregistrer.

Dans **Profil → Ma fidélité**, chaque carte affiche les offres visibles de son agence par ordre de points croissant, avec la progression vers chaque seuil. Un programme suspendu masque les récompenses. Atteindre un palier ne débite aucun point et ne change pas le prix du billet.

Le super administrateur et l’administrateur de l’agence peuvent lire et modifier le catalogue. Les trois routes renvoient la liste complète sous `data`, avec id et version pour chaque offre.

- Envoyer en POST par exemple `{"nom":"Escapade","points":50,"type":"pourcentage","valeur":10,"active":false}`. Le nom est limité à 80 caractères et le seuil doit être un entier de 1 à 1 000 000.
- Les types sont `pourcentage` (entier de 1 à 99), `montant` (entier de 1 à 100 000 000 CDF) et `gratuit` (valeur nulle ou absente).
- En PUT, transmettre les mêmes champs et la dernière `version` de l’offre. En cas de conflit 409, recharger le catalogue. Une saisie invalide renvoie 422.
- `GET /api/voyageur/fidelite` inclut `programme_actif` et `recompenses` pour la carte sélectionnée. Chaque offre contient id, nom, type, valeur, points et manquants. Le seuil est atteint lorsque manquants vaut 0.

## N5 — Utiliser des points pour une réservation individuelle

Appliquer `2026_12_26_000022_loyalty_redemptions` via `php artisan migrate` avant la mise à jour du mobile. Ne pas retirer la migration sur une base contenant des utilisations de points sans préserver les débits et les tarifs d’origine.

1. Le voyageur choisit un siège puis une offre de l’agence. Il vérifie la réduction, le nouveau total et son solde avant de confirmer. Une seule offre est autorisée sur un dossier individuel en CDF.
2. Pour un dossier déjà réservé et encore impayé, le titulaire ouvre **Mes voyages → Utiliser mes points au guichet** et confirme sur son appareil. L’agent actualise ensuite la réservation. Il ne peut pas dépenser les points du voyageur à sa place.
3. Le guichet encaisse le tarif réduit ou l’acompte calculé sur ce tarif. Pour une remise totale, il émet le billet sans règlement. Le délai de retrait reste applicable.
4. Les points sont réservés dès la confirmation de l’offre, en commençant par les crédits qui expirent le plus tôt. L’émission du billet rend le débit définitif tant que la réservation reste valide. Une expiration ou une annulation acceptée libère les points encore valides. Un remboursement seul ne libère pas les points.

### Contrat API des réductions

- `GET /api/voyageur/voyages/{id}/sieges` et `GET /api/voyageur/reservations/{id}/recompenses` renvoient les offres utilisables dans `offres`. Chaque offre contient id, version, nom, points, solde et trois montants en centimes de CDF (initial, remise, net). Les réductions fixes sont plafonnées au tarif et les pourcentages arrondis au centime.
- Pour `POST /api/voyageur/reservations`, conserver le tarif initial en CDF dans `tarif_cdf` et ajouter par exemple `"avantage":{"id":7,"version":1,"net":1000000}`. Réutiliser la même référence en cas de nouvelle tentative identique.
- Pour une réservation existante, envoyer `{"avantage":{"id":7,"version":1,"net":1000000}}` à `POST /api/voyageur/reservations/{id}/recompenses`. Succès 204. Le serveur recalcule les montants. En cas de 409, actualiser le dossier et les offres avant toute nouvelle confirmation.
- Les réservations renvoient le montant net en CDF dans `tarif_cdf` et une copie de l’offre dans `avantage`. Le tarif net du dossier est `tarif_unitaire` côté agence. Pour un règlement au guichet, ajouter `total_attendu` en centimes au POST des règlements. Si le tarif a changé, le serveur refuse le règlement avec 409.
- Le solde de la carte tient compte des débits et réservations de points. Chaque crédit contient `utilises`, le nombre de points réservés ou consommés sur ce crédit.

## N6 — Statistiques de fidélité

Dans **Plus → Fidélité voyageurs**, les onglets **Statistiques**, **Programme** et **Récompenses** séparent le suivi des résultats et les réglages. L’administrateur de l’agence et le super administrateur peuvent consulter le cumul depuis le premier crédit, même si le programme est suspendu. Le bouton d’actualisation recalcule les indicateurs.

- Un membre est un compte ayant reçu des points dans l’agence. Le taux de retour mesure la part des membres crédités sur au moins deux courses distinctes. Il reste indéfini si le programme n’a aucun membre.
- Les points distribués se répartissent entre disponibles, réservés, consommés et expirés. Une réservation sans billet ne bloque les points que jusqu’à son échéance. L’expiration concerne uniquement le reliquat des crédits.
- Les remises comprennent les trajets offerts et les réductions sur les billets émis, hors réservations annulées. Chaque billet compte une fois même si plusieurs crédits ont servi à financer sa remise.
- Les deux classements montrent les dix premiers voyageurs par nombre de voyages crédités et les dix premières versions d’offres par nombre de billets. Les versions sont séparées pour préserver les anciennes conditions.

Aucune nouvelle migration pour N6. Les migrations de fidélité jusqu’à `000022_loyalty_redemptions` doivent être appliquées.

`GET /api/agences/{id}/fidelite/statistiques` renvoie directement un objet JSON privé, sans pagination. Un compte hors périmètre reçoit 403.

| Champ | Signification |
|---|---|
| calcule_le | Instant du calcul en UTC |
| membres, membres_reguliers | Comptes crédités au moins une fois, puis au moins deux fois |
| taux_retour | Pourcentage arrondi au dixième ou null si aucun membre |
| points | distribues, disponibles, reserves, consommes, expires |
| billets, remises_centimes | Nombre de billets avec avantage et total des remises en centimes de CDF |
| voyageurs | Liste des noms et nombres de voyages (nom, voyages) |
| recompenses | Liste des offres (id, version, nom, utilisations, remise_centimes) |

Diviser les montants par 100 pour l’affichage en CDF. Les classements sont limités à dix lignes, les totaux portent sur toutes les lignes éligibles.

## N7 — Impact financier de la fidélité

Dans **Finances → Bilan → Analyser la rentabilité**, choisir **CDF**, puis ouvrir **Impact de la fidélité**. Le périmètre suit les droits de l’administrateur et les filtres d’agence et de succursale de départ.

Le rapport sélectionne les courses avec au moins un dossier fidélité, y compris un dossier annulé ou expiré. Les dates portent sur le départ prévu, en heure de Lubumbashi. Pour chaque course, il reprend tous les billets émis et non annulés en CDF, y compris ceux au plein tarif, et toutes les écritures en CDF liées à cette course. Le bilan général utilise les dates des écritures. Ces deux vues peuvent donc porter sur des mouvements différents.

- Le tarif brut correspond au tarif net des billets augmenté des remises. La valeur faciale des trajets offerts est déjà incluse dans les remises.
- Le résultat comptabilisé correspond aux recettes de l’agence moins les charges affectées à la course. Les remises ne sont jamais déduites une seconde fois. La part de l’agence peut différer du tarif net selon le contrat du chauffeur.
- Les remboursements portent sur les dossiers fidélité. Le rapport distingue les points restitués à la libération de la réservation et ceux déjà expirés à cette date. Un même point peut être réutilisé puis restitué plusieurs fois.
- **À vérifier** limite les totaux et la liste aux courses présentant des écarts. Ouvrir une course pour retrouver les numéros de réservation et les motifs. Aucune correction automatique des écritures.
- Le bilan de course affiche les remises et la valeur des trajets offerts lors du contrôle avant clôture. Les anciens bilans archivés restent inchangés.

Aucune migration supplémentaire pour N7 après la migration de N5.

### Rapport de contrôle

`GET /api/finances/fidelite?devise=CDF&du=2026-12-01&au=2026-12-31&page=1&alertes=0` accepte aussi `Idagence` et `Idsuccursale`. Les dates sont inclusives. Les montants sont des centimes de CDF. Les utilisateurs superAdmin, adminAgence et adminSuccursale restent limités à leur périmètre. Le serveur refuse les autres devises et les filtres hors périmètre.

La réponse contient `bilan` sur l’ensemble filtré, `data` (10 courses par page), `total`, `current_page` et `last_page`. Les totaux et les lignes utilisent les mêmes champs.

| Champs | Signification |
|---|---|
| brut, remises, net | Tarifs théoriques, remises, tarifs facturés |
| offerts, valeur_offerts | Nombre de billets gratuits et valeur faciale totale |
| encaisse_net | Montant déjà payé sur les billets actifs de la sélection |
| remboursements | Remboursements sur les dossiers fidélité, annulations incluses |
| points_restitues, points_perimes | Volumes de points libérés, ventilés selon leur validité à la libération |
| anomalies | Nombre de réservations à contrôler |

Chaque ligne ajoute id, nom, statut, depart, recettes_agence, charges, resultat et alertes (reservation, motifs). Le contrôle compare la remise au tarif enregistré, le net payé au journal des règlements et le coût en points aux crédits mobilisés. Il recherche aussi les crédits dépassés et les incohérences de titulaire ou d’agence. Avec `alertes=1`, une course retenue conserve tous ses montants.

Le bilan de course peut inclure `devises.CDF.remises` et `devises.CDF.valeur_offerts`, tous deux en centimes.

## N8 — Alertes de fidélité

Appliquer la migration `2026_12_26_000023_loyalty_alerts` avec `php artisan migrate` avant de mettre à jour le mobile.

Dans **Espace voyageur → Alertes → Fidélité**, ouvrir les préférences pour choisir les catégories. Toucher une alerte pour la marquer comme lue ou utiliser l’action de lecture groupée. Le bouton des cartes ouvre directement **Profil → Ma fidélité**.

- Le compte conserve les préférences et la lecture. Les six catégories sont activées au départ. Le compteur de fidélité indique les alertes non lues du flux courant.
- Le flux est synchronisé chaque minute dans l’espace voyageur actif. Il inclut les gains, utilisations et restitutions des 30 derniers jours, les récompenses accessibles, le prochain palier atteignable en un voyage crédité et les points disponibles expirant dans les sept jours.
- Seule l’émission du billet confirme l’utilisation des points. Après annulation ou expiration du dossier, seuls les points encore valides au moment de la libération sont signalés comme restitués.
- Sur une version native compatible, le voyageur peut autoriser un rappel local la veille de l’expiration à 9 h, heure de Lubumbashi. Le rappel est regroupé par date, sans montant ni nom sur l’écran verrouillé. Les dix prochaines dates sont programmées après synchronisation. La déconnexion les supprime.
- Expo Go et le web conservent le flux dans l’application. Les rappels locaux dépendent de la dernière synchronisation et des autorisations de l’appareil. Les autres événements ne déclenchent pas de push distant.

### Contrat du flux de fidélité

Utiliser un jeton voyageur sur `/api/voyageur/fidelite/alertes`. GET et PATCH renvoient le flux privé actualisé avec `preferences`, `data` et `rappels`. Les rappels sont des instants UTC au format ISO. Le choix d’autoriser leur programmation reste local à l’appareil.

- `data` contient au maximum 30 alertes. Chaque entrée comporte id, type, agence, message, date (ISO UTC ou null pour les états courants) et lu. Les alertes non lues sont prioritaires, puis les expirations. L’identifiant est opaque pour le client.
- Un PATCH partiel comme `{"preferences":{"proche":false,"gain":true}}` préserve les autres catégories. Les clés admises sont gain, disponible, proche, expiration, utilisation et restitution.
- Pour signaler une lecture, envoyer en PATCH `{"lus":["gain-15"]}` en reprenant les identifiants reçus, au plus 30 par requête. Les 200 derniers identifiants signalés sont conservés sur le compte. Les deux modifications peuvent être combinées.

## O1 — Accès aux courses et aux billets

Pour une course entrante, la succursale d’arrivée peut suivre la course et confirmer l’arrivée. Les réponses de `GET /api/courses` et `GET /api/courses/{id}` omettent la relation `passagers` si la succursale du compte est uniquement celle d’arrivée. Le détail conserve le bilan agrégé nécessaire à la clôture. La succursale de départ conserve sa billetterie. Le filtre `reservation=1` limite les résultats aux départs du guichet.

Côté client, vérifier le rôle et la succursale avant d’afficher les actions de billetterie. Une relation absente ne permet pas de conclure que le véhicule est vide. Isoler les données en cache par compte, rôle, agence et succursale. Sur une réponse 401, 403 ou 404, masquer les données précédentes de la course. Les notifications dont la destination ne correspond plus aux droits du compte restent consultables sous forme de texte.

## O2 — Contrôle des règlements et rapprochement de caisse

Le mobile communique au serveur le montant net déjà payé et le numéro du dernier reçu lors des paiements et remboursements de billets et colis. Un changement depuis l’ouverture du dossier entraîne un refus et une actualisation. Après une réponse incertaine, vérifier le reçu associé à la référence avant de saisir une autre opération.

Le serveur vérifie la concordance entre les reçus et les montants enregistrés. Pour un billet, il vérifie également les affectations par siège. Pour un colis, la reprise d’un ancien paiement est incluse dans le solde sans créer un nouvel encaissement. En cas d’écart persistant, rapprocher les justificatifs et les reçus. Aucune correction automatique des écritures historiques.

La caisse suit les mouvements selon leur date et leur mode de paiement. Le bilan de clôture de la course conserve les montants connus lors de la confirmation. Un paiement ultérieur actualise le bilan courant. La part agence ventilée à la clôture ne constitue pas un deuxième mouvement de caisse. Les commissions déjà comprises dans le salaire ne sont pas à ressaisir comme dépense.

Aucune migration supplémentaire pour O2.

### Intégration des guichets web et mobile

Sur `POST /api/passagers/{id}/reglements` et `POST /api/colis/{id}/reglements`, envoyer les deux valeurs affichées lors de la confirmation.

| Champ | Valeur |
|---|---|
| `paye_avant` | Net déjà payé sur tout le dossier en centimes, même si le règlement vise un seul siège. Pour les colis, utiliser `paye_centimes`, reprise comprise. |
| `dernier_recu` | Identifiant maximal des reçus de ce dossier, ou 0 si aucun reçu. Ce numéro change même si une opération inverse rétablit le même solde. |

Lire l’historique avec GET sur le même chemin. Ne pas interpréter un échec de lecture comme une liste vide. Pour l’émission initiale au guichet, transmettre les deux valeurs à 0 et `total_attendu` en centimes après réduction. La vérification du dossier reste active pour les anciens clients. Pour compatibilité, le contrôle d’obsolescence ne compare que les champs fournis. Le champ `paye_avant` reste obligatoire sur les colis.

En cas de réponse perdue, réutiliser la référence et les montants de la tentative initiale. Le serveur reconnaît le reçu déjà créé avant de comparer le solde. Pour une nouvelle référence, un état périmé ou une incohérence comptable déclenche une réponse 409. Recharger les données puis faire confirmer tout nouveau mouvement par l’agent.

## O3 — Listes de courses et de colis

Les routes GET /api/courses et GET /api/colis conservent leur contrat. Utiliser `compact=1` et `page` pour obtenir des pages de 20 lignes. Une réponse tronquée ne vaut pas une page vide. Conserver les résultats déjà chargés pendant une panne transitoire et proposer une nouvelle tentative pour la page en échec.

Sur mobile, la première page visible se synchronise toutes les 30 secondes pour les courses et toutes les 20 secondes pour les colis. Après chargement de plusieurs pages, tirer la liste vers le bas pour la rafraîchir. Au retour sur l’écran, les données sont relues si elles datent de plus de 10 secondes pour une page ou de 60 secondes pour plusieurs pages. Les invalidations après modification restent prioritaires.

Déploiement Laravel via `php artisan migrate`. Le test `php artisan test --filter=test_mobile_list_volume` vérifie le nombre de lignes et de requêtes SQL sur une base de test isolée avec 2 001 courses et 2 001 colis. Définir `MOTOKA_PROFILE=1` pour afficher les durées et la taille des réponses.

## O4 — Reprise après une coupure

Pour POST /api/courses, transmettre `reference_creation` (facultative, 64 caractères ASCII au maximum, lettres, chiffres, tiret ou soulignement). Réutiliser la même valeur pour toute nouvelle tentative du même formulaire. Si cet utilisateur a déjà enregistré la course avec cette référence, le serveur répond 409. Consulter la liste avant de créer un autre trajet. Appliquer la migration 000025 avant de déployer le mobile.

Le mobile détecte les échecs réseau et les réponses 502, 503 et 504 pour les comptes connectés au journal. Il vérifie /me au retour au premier plan et toutes les 30 secondes au premier plan. La consultation des listes et détails déjà ouverts repose sur le cache en mémoire de la session (30 minutes après fermeture de l’écran). Seuls les trajets explicitement téléchargés sont disponibles après redémarrage dans le journal.

En cas de coupure, garder les formulaires ouverts. Les créations et les règlements ne sont jamais envoyés automatiquement au retour du réseau. Vérifier les reçus et le solde avant toute nouvelle tentative. Les dépenses et les signalements enregistrés dans le journal suivent leur procédure de synchronisation habituelle.

## P2 — Livraison des codes

En production, `POST /api/register-agence/code` et `POST /api/mot-de-passe/code` renvoient HTTP 503 si le transport configuré enregistre les messages dans les journaux ou en mémoire, même en secours. Le client doit indiquer que le service est indisponible.

Pour la création d’agence, une erreur de transport déclenche HTTP 503 et invalide le code. Pour la récupération, HTTP 202 signifie que la demande est acceptée. Le même message est renvoyé pour une adresse connue ou inconnue. En cas d’échec de livraison différée, le code est invalidé et la limitation de 60 secondes reste active. Aucun code ne figure dans la réponse.
