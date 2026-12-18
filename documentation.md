# Motoka · Contrat HTTP pour le web et le mobile

État du 18 décembre 2026 · Laravel `backEvoluer` · Expo `adminAgence` · étape 17, support à deux niveaux.

Ce document accompagne les deux dépôts. La référence de maintenance est `documentation.md` côté Laravel. Sa copie mobile est `src/documentation.md`. Les chemins ci-dessous sont relatifs à `/api`, sauf dans [l’inventaire complet](#routes). Les valeurs et identifiants sont fictifs. Les réponses montrées sont des extraits.

[Session](#session) · [Accès](#acces) · [Administration](#administration) · [Flotte](#flotte) · [Transport](#transport) · [Colis](#colis) · [Caisse et paie](#finance) · [Support](#support) · [Recette](#recette) · [Routes](#routes)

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
5. Pour l’inscription publique `POST /register-agence`, fournir `agence_nom`, `agence_email`, `agence_telephone`, `admin_name`, `admin_email`, `admin_password` et `admin_telephone`. La réponse 201 contient `agence`, `admin` et `token`.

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

**Agences.** `GET /agences?page=1&q=...`, `GET /agences/{id}`, `POST /agences`, `PUT /agences/{id}` et `DELETE /agences/{id}` sont réservés à la plateforme. Fournir `nom`, `email`, `telephone`. Formules `starter`, `business`, `enterprise`. Statuts `actif`, `suspendu`, `ferme`. `PUT /agences/{id}/toggle-status` bascule l’état. Pour imposer un état connu, le mobile envoie `statut_enum` via la modification de l’agence. `GET /agence` et `PUT /agence/settings` concernent l’agence courante.

**Abonnements.** `GET /abonnements` renvoie les plans. `GET /agences/{id}/abonnement` renvoie `agence`, `plan`, `expiration`, `expire`, `usage` et `historique`. Les quotas utilisateurs, véhicules et succursales sont partagés par toute l’agence. L’historique est masqué au responsable de succursale. La plateforme peut modifier `prix_mensuel`, `prix_annuel`, `max_utilisateurs`, `max_vehicules` et `max_succursales` via `PUT /abonnements/{id}`, changer la formule via `PUT /agences/{id}/update-plan` avec `plan_enum` et renouveler via `POST /agences/{id}/renouveler`. Reprendre exactement la formule, le tarif et l’expiration lus dans le résumé, y compris `null` si l’expiration est absente.

```json
{"periode":"mensuel","plan":"business","tarif":50,"expiration":null}
```

`periode` accepte `mensuel` ou `annuel`. Un conflit 409 impose de relire le résumé.

**Succursales.** `POST /succursales` reçoit `nom`, `ville`, `adresse`, `telephone`, éventuellement `Idmanager` et le périmètre `Idagence`. L’agence ne se modifie pas sur une fiche existante. Pour choisir un responsable actif disponible, interroger `GET /succursales/responsables?Idagence=2&Idsuccursale=8`. La réponse est un tableau de comptes. Omettre la succursale à la création. `Idmanager: null` permet de retirer le responsable sur la fiche.

**Comptes.** `GET /admin/users` admet `page`, `q`, `role_enum`, `est_actif`, `Idagence` et `Idsuccursale`. Pour créer, utiliser le chemin du rôle sous `/admin/users/` — `admin-agence`, `admin-succursale` ou `dispatcher`. Pour désigner le responsable dès la création, inclure `responsable` dans le corps de `POST /admin/users/admin-succursale`.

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

`PUT /vehicules/{id}/kilometrage` reçoit `kilometrage`, sans diminution. Exemple de saisie via `POST /vehicules/{id}/maintenances`.

```json
{"reference":"entretien-001","Type_Enum":"vidange","Date_maintenance":"2026-12-15","Kilometrage":12500,"prochain_km":17500,"CoutMaintenance":25000}
```

Types `vidange`, `pneus`, `freins`, `moteur`, `electrique`, `autres`. Réutiliser la référence en cas de nouvelle tentative. Un coût positif produit une dépense liée. Lire ensuite l’historique et `GET /vehicules/{id}/alertes`.

<a id="transport"></a>
## 5. Itinéraires, courses et billets

### Préparer le formulaire

- `GET /courses/succursales?Idagence=2` fournit les destinations de l’agence, y compris pour un responsable limité à sa succursale. L’agence choisit les deux extrémités. Le départ du responsable local est imposé par le serveur. Les succursales doivent être distinctes.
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
| Signal du chauffeur | `POST /courses/{id}/signaler` avec `{"etape":"arrivee"}` | `arrivee_signale_le` après départ confirmé. Aucun encaissement à ce stade |
| Arrivée directe ou confirmée | `PUT /courses/{id}` avec `{"statut_enum":"termine","mode_paiement":"especes","part_confirmee":2000}` | Responsable de destination ou administration supérieure. `arrivee_confirme_le`, `arrivee_confirme_par`, libération, réception, règlement et gains |
| Annulation | `PUT /courses/{id}` avec `{"statut_enum":"annulee"}` ou `DELETE /courses/{id}` | Annulation métier et libération des affectations. Une course clôturée est verrouillée |

Lire `montant_agence` sur le détail juste avant la clôture et utiliser sa valeur pour `part_confirmee`. Le montant peut différer de `PrixReel`. En cas de conflit, rafraîchir avant toute nouvelle confirmation. La date planifiée `departureTime` est indépendante des quatre horodatages. Le dispatcher ne confirme pas le départ ou l’arrivée.

### Réserver et émettre un billet

`GET /passagers?Idcource=42&page=1` liste les voyageurs. Pour une course passager ou mixte en attente, réserver via `POST /passagers`.

```json
{"Idcource":42,"nomPassager":"Alex","telephone":"0990000002","nombre_sieges":2,"tarif_unitaire":1000,"devise":"CDF","reference":"reservation-42-1"}
```

La capacité provient du véhicule ou des places prévues. Utiliser `POST /passagers/{id}/billet` pour émettre, `PUT /passagers/{id}` pour modifier et `DELETE /passagers/{id}` pour annuler si le dossier le permet. Émettre ou annuler les réservations avant le départ. Le mode historique `tarif_paye` encaisse directement et ne se mélange pas aux réservations `tarif_unitaire` sur la même course.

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

**Liste.** `GET /support?niveau=interne&statut=ouvert&page=1`. Recherche `q` par numéro, sujet ou catégorie. Envoyer explicitement `niveau` pour séparer les onglets. Sans ce filtre, la liste réunit les demandes visibles par le compte.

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

`GET /dashboard` renvoie un accueil et le compte. L’interface compose ses indicateurs à partir des listes et du rapport financier. Les notifications générales de l’étape 18, la carte de guidage, les évaluations individuelles, le suivi GPS temps réel et les exports de rapports ne disposent pas de routes métier dédiées dans cet inventaire. Les alertes d’entretien sont disponibles. La suppression d’un itinéraire inutilisé existe côté API même si l’action mobile reste à compléter.

<a id="routes"></a>
## 10. Inventaire des routes Laravel

Relevé par `php artisan route:list --path=api --json`. Les 107 déclarations incluent une route de prestataire. Les chemins incluent ici le préfixe `/api`. Les paramètres entre accolades sont remplacés par les identifiants réels. Une ligne regroupe les verbes d’une même déclaration, sans afficher `HEAD`. « Session » désigne le middleware Sanctum. Les règles de rôle et de périmètre s’ajoutent à cette vérification. Le webhook du prestataire de transport est hors du parcours web.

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
| POST | `/api/courses/{id}/signaler` | Session | `CourseControlleur@signal` |
| GET | `/api/dashboard` | Session | `Closure` |
| GET | `/api/depenses` | Session | `DepenseController@index` |
| POST | `/api/depenses` | Session | `DepenseController@store` |
| GET | `/api/depenses/{depense}` | Session | `DepenseController@show` |
| POST | `/api/depenses/{id}/annuler` | Session | `DepenseController@annuler` |
| GET | `/api/finances/rapport` | Session | `TransactionFinanceController@rapport` |
| GET | `/api/itineraries` | Session | `ItineraryController@index` |
| POST | `/api/itineraries` | Session | `ItineraryController@store` |
| GET | `/api/itineraries/{itinerary}` | Session | `ItineraryController@show` |
| PUT / PATCH | `/api/itineraries/{itinerary}` | Session | `ItineraryController@update` |
| DELETE | `/api/itineraries/{itinerary}` | Session | `ItineraryController@destroy` |
| POST | `/api/login` | Public | `AuthController@login` |
| POST | `/api/logout` | Session | `AuthController@logout` |
| GET | `/api/me` | Session | `AuthController@me` |
| GET | `/api/passagers` | Session | `PassagerController@index` |
| POST | `/api/passagers` | Session | `PassagerController@store` |
| POST | `/api/passagers/{id}/billet` | Session | `PassagerController@issue` |
| GET | `/api/passagers/{passager}` | Session | `PassagerController@show` |
| PUT / PATCH | `/api/passagers/{passager}` | Session | `PassagerController@update` |
| DELETE | `/api/passagers/{passager}` | Session | `PassagerController@destroy` |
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
