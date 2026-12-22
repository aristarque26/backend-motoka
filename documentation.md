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

Permis de 5 à 20 lettres majuscules ou chiffres et date future. Contrats `salarie` ou `adherent`. Le passage au contrat `adherent` déclenche une recette en USD, avec `frais_adhesion` de 50 par défaut. Confirmer le montant et le mode de paiement avant ce changement. États `statut_Enum` — `dispo`, `en_course`, `conge`, `suspendu`. Le statut `en_course` dépend de la course active. La liste accepte aussi `statut=incomplet`. Les gains `revenu` et `NbreCourse` sont calculés sur les courses terminées. `NoteMoyenne` existe, sans circuit complet de notation.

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
| Signal du chauffeur | `POST /courses/{id}/signaler` avec `{"etape":"arrivee"}`` | `arrivee_signale_le` après départ confirmé. Aucun encaissement à ce stade |
| Arrivée directe ou confirmée | `PUT /courses/{id}` avec `{"statut_enum":"termine","mode_paiement":"especes","part_confirmee":2000}` | Responsable de destination ou administration supérieure. `arrivee_confirme_le`, `arrivee_confirme_par`, libération, réception, règlement et gains |
| Annulation | `PUT /courses/{id}` avec `{"statut_enum":"annulee"}` ou `DELETE /courses/{id}` | Annulation métier et libération des affectations. Une course clôturée est verrouillée |

Lire `montant_agence` sur le détail juste avant la clôture et utiliser sa valeur pour `part_confirmee`. Le montant peut différer de `PrixReel`. En cas de conflit, rafraîchir avant toute nouvelle confirmation. La date planifiée `departureTime` est indépendante des quatre horodatages. Le dispatcher ne confirme pas le départ ou l’arrivée.

### Réserver et émettre un billet

Les courses acceptent `arrivalTime` facultatif en ISO 8601, strictement après `departureTime`. Envoyer null pour effacer l’arrivée prévue. Les deux horaires sont saisis par l’utilisateur.

Pour réserver ou modifier, `sieges` est une liste facultative de numéros distincts de 1 à `capacite_sieges`, de longueur `nombre_sieges`. Si elle est omise à la création, le serveur affecte les premières places libres. Conflit 409 si un siège est pris. Lire les places occupées dans les passagers non annulés de la course.

**Étape 24A**. Pour trois sièges, envoyer par exemple `{"nomPassager":"Patrick","nombre_sieges":3,"accompagnants":["Sarah","Michel"],"sieges":[2,3,4]}` en complément du tarif et de la course. Les accompagnants suivent le premier voyageur dans l’ordre des sièges. Fournir un nom par place supplémentaire à la création et lors d’un changement d’effectif. Pour compléter les anciens dossiers déjà émis, envoyer uniquement `accompagnants` par PUT. Seuls les noms manquants sont alors modifiés.

L’émission via `POST /passagers/{id}/billet` confirme la réservation. Parcourir `data.voyageurs[]` (id, nom, siege, billet, embarque_le). Chaque QR encode le seul numéro individuel. Le champ historique `data.billet` désigne le premier voyageur. Afficher le tarif unitaire par billet et compter le total de réservation une seule fois.

Avant le départ, envoyer `POST /courses/{id}/embarquement` avec `{"billet":"MTK-0123456789ABCDEF"}`. Lire `voyageur` pour la personne contrôlée et `data` pour la réservation actualisée. Le champ `data.embarque_le` est renseigné après le dernier contrôle. Un billet annulé, inconnu sur cette course ou sans nom renvoie 422. Un second contrôle ou une annulation après le premier embarquement renvoie 409. Le manifeste exclut les réservations annulées. Présenter un avertissement avant le départ si un voyageur reste sans contrôle.

`GET /passagers?Idcource=42&page=1` liste les voyageurs. Pour une course passager ou mixte en attente, réserver via `POST /passagers`.

```json
{"Idcource":42,"nomPassager":"Alex","telephone":"0990000002","nombre_sieges":2,"tarif_unitaire":1000,"devise":"CDF","reference":"reservation-42-1"}
```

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

Tous les montants sont en centimes. `data.total` et `data.succursales[]` indiquent billets, rembourses, autres, depenses, especes (net), fond et theorique (fond + espèces nettes). Le détail contient aussi agents, modes (nets), impayes et session. Le journal compte les mouvements à leur date réelle. Pour les courses à billets, la part agence automatique est exclue des entrées. Les champs agence et chauffeur ventilent les courses clôturées ce jour en CDF. Les champs attendu et creances concernent les billets émis et non annulés du jour de départ confirmé, à défaut prévu, à défaut de création de la course. Les créances sont actualisées jusqu’à la clôture de la caisse.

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

`POST /colis` enregistre l’envoi au départ. Exemple avec calcul au poids.

```json
{"reference":"envoi-42-1","Idagence":2,"Idsuccursale":8,"nomExpediteur":"Marie","TelephoneExpedit":"0990000003","nomDestinateur":"Paul","telephone_destinataire":"0990000004","Poids":2.5,"methode_calcul_prix":"poids","tarif_kg":200,"devise":"CDF"}
```

Pour le mode `manuel` fournir `prix`. La création renvoie `data.Idcolis`, `data.CodeColis` et un code `otp` au premier niveau. Le présenter à l’opérateur pour transmission au destinataire. Ne pas conserver le code dans les journaux ou le cache applicatif.

1. Ajouter directement `Idcource`, et éventuellement `Idpassager`, ou chercher les envois libres via `GET /colis?pour_course=42&libre=1` puis appeler `POST /courses/42/colis` avec `{"colis_ids":[11,12]}`. Les colis doivent relever du départ et de l’agence de la course.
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
| `GET /notifications?page=1&non_lues=1` | Page Laravel de 20 lignes sous `data`, dernières en premier. Le filtre facultatif `type` accepte `course`, `colis`, `retrait`, `support`, `vehicule` ou `salaire` et se combine avec `non_lues` |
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

Les notifications push système et les évaluations individuelles ne disposent pas de routes métier dédiées dans cet inventaire. Les alertes d’entretien sont disponibles. Le mobile ouvre Google Maps pour le guidage et permet de supprimer une ligne inutilisée.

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
| POST | `/api/documents/logo/{id}` | Session | `DocumentController@logo` |
| GET | `/api/documents/{type}/{id?}` | Session | `DocumentController@download` |
| GET | `/api/finances/affectations` | Session | `ProfitController@options` |
| GET | `/api/finances/caisse` | Session | `CashController@index` |
| GET | `/api/finances/caisse/historique` | Session | `CashController@history` |
| POST | `/api/finances/caisse` | Session | `CashController@change` |
| GET | `/api/finances/rapport` | Session | `TransactionFinanceController@rapport` |
| GET | `/api/finances/rentabilite` | Session | `ProfitController@index` |
| GET | `/api/flotte` | Session | `PositionController@fleet` |
| GET | `/api/itineraries` | Session | `ItineraryController@index` |
| POST | `/api/itineraries` | Session | `ItineraryController@store` |
| GET | `/api/itineraries/{itinerary}` | Session | `ItineraryController@show` |
| PUT / PATCH | `/api/itineraries/{itinerary}` | Session | `ItineraryController@update` |
| DELETE | `/api/itineraries/{itinerary}` | Session | `ItineraryController@destroy` |
| POST | `/api/login` | Public | `AuthController@login` |
| POST | `/api/logout` | Session | `AuthController@logout` |
| GET | `/api/me` | Session | `AuthController@me` |
| GET | `/api/notifications` | Session | `NotificationController@index` |
| GET | `/api/notifications/compteur` | Session | `NotificationController@count` |
| POST | `/api/notifications/marquer-lue/{id}` | Session | `NotificationController@read` |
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
| PUT | `/api/vehicules/{vehicule}/kilometrage` | Session | `VehiculeController@updateKilometrage` |
| PUT | `/api/vehicules/{vehicule}/liberer` | Session | `VehiculeController@liberer` |
| PUT | `/api/vehicules/{vehicule}/maintenance` | Session | `VehiculeController@mettreMaintenance` |
| POST | `/api/vehicules/{vehicule}/maintenances` | Session | `VehiculeController@recordMaintenance` |
| GET | `/api/vehicules/{vehicule}/maintenances` | Session | `VehiculeController@maintenances` |
| PUT | `/api/vehicules/{vehicule}/remettre-service` | Session | `VehiculeController@remettreEnService` |
