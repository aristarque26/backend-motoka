# Motoka — Audit O9 du 28 décembre 2026

**Décision proposée** — Différer la mise en production. Le développement local peut continuer. Ce rapport décrit les copies de travail du mobile sur `main` et du backend sur `backEvoluer`, y compris les changements locaux de la phase O. Aucun accès aux consoles EAS, Firebase, au fournisseur de messagerie ni à un serveur de production n’a été utilisé. Aucune livraison réelle n’a été déclenchée.

## 1. Priorités avant le pilote

| Sujet | Constat local | Critère de validation |
| --- | --- | --- |
| Dépendances PHP | Trois avis de sécurité concernent deux paquets utilisés en production. | Corriger les versions, relancer les tests et obtenir un audit sans ces trois avis. |
| Déploiement de l’API | Laravel 12.78.0, PHP 8.3.15, environnement local avec débogage. Le mobile utilise par défaut http://10.0.2.2:8000/api. | Déployer un environnement de recette distinct avec APP_ENV=production, APP_DEBUG=false, APP_URL et EXPO_PUBLIC_API_URL en HTTPS. Vérifier /up, connexion, documents et accès avec un téléphone hors du réseau du développeur. |
| E-mails | Le transport actif est log. Les codes d’inscription d’agence et de récupération sont inscrits dans les journaux locaux. | Tester les deux flux avec des adresses de recette et vérifier la réception effective, le refus d’un code expiré et le refus d’une seconde utilisation. |
| Planificateur | Six tâches enregistrées. Le lancement périodique sur l’hébergement reste à démontrer. | Observer les exécutions et les effets attendus en recette. |
| Sauvegarde | 95 migrations enregistrées, aucune en attente, contrôle SQLite quick_check OK et aucune violation des clés étrangères. | Restaurer une sauvegarde de la base et des fichiers dans un environnement isolé, vérifier les reçus, les documents et les soldes. Conserver APP_KEY séparément. Mesurer la durée de reprise. |

## 2. Dépendances

Les chiffres proviennent des audits de cette exécution. Les gestionnaires comptabilisent différemment les paquets et les avis. Ne pas additionner ces chiffres ni les assimiler au précédent total GitHub.

- Mobile, `npm audit` et `npm audit --omit=dev` donnent zéro vulnérabilité signalée.
- Backend, `npm audit` signale dix entrées dont trois critiques, six élevées et une faible. `npm audit --omit=dev` donne zéro. Traiter aussi ces outils avant de compiler les ressources et vérifier le résultat de la compilation.
- Backend, `composer audit --locked --no-dev` signale [un avis élevé sur laravel/serializable-closure](https://github.com/laravel/serializable-closure/security/advisories/GHSA-m597-c24f-qfh7) et deux sur nesbot/carbon, [moyen](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c) et [faible](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8).
- La simulation Composer ciblée propose laravel/serializable-closure 2.0.13 → 2.2.0 et nesbot/carbon 3.16.1 → 3.17.0. Aucun changement de dépendance appliqué. Rejouer les contrôles de dates, échéances, réservations et clôtures.
- `npx expo install --check` recommande expo ~56.0.24 au lieu de 56.0.8 et react-native-screens ~4.26.0 au lieu de 4.25.2. Ce sont des écarts de compatibilité.

## 3. Configurations reportées

### SMTP et comptes

Configurer côté serveur MAIL_MAILER=smtp, MAIL_HOST, MAIL_PORT, MAIL_SCHEME et, selon le fournisseur, MAIL_USERNAME et MAIL_PASSWORD. Renseigner MAIL_FROM_ADDRESS et MAIL_FROM_NAME avec un expéditeur autorisé. Contrôler aussi MAIL_URL si elle est définie. Reconstruire le cache de configuration dans l’environnement cible. Les envois de codes actuels sont synchrones. Vérifier le cache partagé servant aux codes et aux limitations de tentatives. Ne jamais recopier les codes ou les identifiants dans les rapports.

### Notifications Android et iOS

Le module Expo Notifications existe. L’identifiant Android local est com.motoka.admin. Le projet EAS, le fichier client Firebase, le client de développement et l’identifiant iOS ne sont pas renseignés ou installés dans la copie inspectée. Les valeurs injectées lors d’une compilation distante restent à contrôler.

1. Confirmer le package Android et le projet EAS, puis renseigner EXPO_PUBLIC_EAS_PROJECT_ID. Vérifier la correspondance du package avec google-services.json ou GOOGLE_SERVICES_JSON.
2. Configurer les identifiants FCM v1 dans EAS. La clé privée du compte de service ne doit pas être intégrée au mobile. EXPO_ACCESS_TOKEN reste uniquement sur Laravel si la sécurité renforcée Expo est activée.
3. Installer expo-dev-client pour le profil de développement et compiler. Sur deux comptes de recette, tester permission, réception en arrière-plan, ouverture de la bonne fiche, désactivation d’une catégorie et déconnexion. Vérifier les reçus du fournisseur et la réception réelle séparément.
4. Pour une livraison iOS, confirmer MOTOKA_IOS_BUNDLE_ID et APNs. Les notifications internes restent un parcours distinct.

### Carte et GPS

La clé Google Maps Android n’est pas injectée dans la configuration inspectée. Prévoir la configuration du plugin react-native-maps pour le build autonome et vérifier les restrictions par package et certificat de signature. Tester la carte embarquée séparément du guidage externe. Contrôler le suivi volontaire du chauffeur en premier plan, en arrière-plan, après arrêt et après déconnexion.

### Configuration à protéger

Le fichier .env Laravel n’est pas suivi. Les exemples ne documentent pas encore toutes les variables Expo. Le dépôt mobile ignore .env et .env*.local, mais pas .env.production ni .env.staging. Le backend ignore .env.production mais pas .env.staging. Avant de préparer des fichiers propres aux environnements, vérifier leur exclusion par Git et le contenu de la compilation. Ne placer aucun secret dans une variable EXPO_PUBLIC_*.

## 4. Exploitation et recette finale

Programmer `php artisan schedule:run` chaque minute sur l’hébergement. Contrôler les deux tâches par minute (motoka:push, reservations:expirer), les deux tâches horaires (positions:purge, vehicules:alertes) et les deux tâches quotidiennes à Lubumbashi (abonnements:alertes à 08 h, finances:retards à 08 h 15). Le pilote de file configuré est database. Vérifier les travaux réellement envoyés en file avant de dimensionner les workers.

La phase O8 a validé 73 tests Laravel, 78 tests mobiles et 2 parcours d’intégration. Rejouer après correction. Les répétitions de paiement et les conflits de siège ont été testés séquentiellement. Prévoir deux requêtes simultanées en recette sur le moteur de base cible. Terminer les essais caméra, impression physique, réseau instable, redémarrage, notifications et parcours authentifiés sur appareil. Vérifier le retour à la version précédente avant diffusion.

## Références

[Déploiement Laravel](https://laravel.com/docs/12.x/deployment) · [Courrier](https://laravel.com/docs/12.x/mail) · [Planificateur](https://laravel.com/docs/12.x/scheduling) · [Notifications Expo](https://docs.expo.dev/push-notifications/push-notifications-setup/) · [FCM v1](https://docs.expo.dev/push-notifications/fcm-credentials/) · [Cartes Expo](https://docs.expo.dev/versions/latest/sdk/map-view/)

## Suivi P1 du 29 décembre 2026

Les constats du 28 décembre ci-dessus restent la référence avant correction. Les contrôles suivants portent sur les nouvelles versions.

| Périmètre | Résultat |
| --- | --- |
| Application mobile | Expo 56.0.24 et react-native-screens 4.26.2 installés. Contrôle Expo, TypeScript, 78 tests et export Android réussis. |
| Ressources Laravel | Vite 7.3.8, esbuild 0.28.2 et Axios 1.23.0 installés. Compilation de production réussie. |
| npm des deux dépôts | Aucun avis signalé par les audits complets et ceux sans les dépendances de développement. |
| PHP installé | laravel/serializable-closure 2.2.0 et nesbot/carbon 3.17.0 installés. 73 tests Laravel réussis, 1 844 assertions. |
| PHP verrouillé | Neuf paquets mis à jour dans composer.lock. Aucun avis signalé par composer audit --locked, avec ou sans les dépendances de développement. |

**Installation PHP à terminer avant déploiement.** Les téléchargements GitHub des sept autres paquets ont échoué. L’audit des dépendances effectivement installées signale encore neuf avis sur cinq paquets. Les tests locaux ne valident donc pas encore les sept versions restantes.

Dans le backend, relancer `composer install --no-interaction --prefer-dist`, puis `composer audit`, `composer audit --locked` et `php artisan test`. Rejouer ensuite `node --test tests/course.integration.cjs` dans le mobile. Vérifier en particulier les validations d’e-mail, le rendu des documents et les parcours de réservation avant de lever la réserve.
