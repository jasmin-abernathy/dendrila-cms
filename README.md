# Dendrila CMS

**Installation dans le navigateur.** [Télécharger l’installateur](https://github.com/jasmin-abernathy/dendrila-cms/releases). Téléchargez `preparer-dendrila.html` dans les fichiers de la version publiée. Ouvrez cette page pour générer un code unique et le seul fichier à déposer chez l’hébergeur, `installer.php`. L’assistant prépare le dossier privé, propose les six thèmes et ouvre le back-office après la création du compte propriétaire. Un domaine HTTPS et PHP 8.5 avec `pdo_sqlite` sont nécessaires. La base SQLite privée est créée automatiquement. [Guide d’installation et d’utilisation](docs/INSTALLATION.md)

Les fichiers attachés aux versions publiées sont les téléchargements de référence ; les artefacts de CI, eux, expirent après 14 jours. [Builds de l’installateur](https://github.com/jasmin-abernathy/dendrila-cms/actions/workflows/web-install-release.yml)

Noyau CMS modulaire, pilotable par **Mon Manager Web (MMW)** et réutilisable par plusieurs sites.

Ce dépôt ne remplace pas l'application `jasmin-abernathy/lepotager-site-manager`.
Il fournit le **noyau serveur générique** qui permet à plusieurs sites différents
d'exposer à MMW des contenus, médias, rôles, révisions, workflows éditoriaux et modules
sans recréer un back-office spécifique pour chaque client.

## Objectif V1

La V1 est considérée exploitable lorsque :

- un nouveau site peut être branché sans modification du code de l'application MMW ;
- les contenus structurés, médias, menus, brouillons et publications sont gérés ;
- les modifications sont versionnées et restaurables ;
- les rôles et permissions sont configurables ;
- les primitives restent compatibles avec le protocole MMW ;
- au moins deux sites différents utilisent le même noyau ;
- un kit fonctionnel peut être instancié sans forker le moteur ;
- un style visuel peut être changé sans modifier le kit fonctionnel.

## Priorités

1. CMS Core générique.
2. Modèles de contenu.
3. Rôles et permissions.
4. Brouillons / publication / dépublication.
5. Révisions et restauration.
6. Navigation.
7. Bibliothèque média et SEO essentiel.
8. Vie privée et consentement natifs (Dendrila Privacy).
9. Kits fonctionnels Artisan/TPE puis Association.
10. Galerie de styles visuels indépendante des kits métier.

Voir `docs/ROADMAP.md`.

La composition visuelle est volontairement séparée du métier : `docs/DESIGN-STYLES.md` décrit les presets graphiques et `docs/SITE-COMPOSITION.md` la combinaison kit fonctionnel + style visuel + identité de marque.

**Dendrila Privacy fait partie du socle du CMS.** Chaque site dispose nativement d'un état local de vie privée, d'un moteur générique d'inspection de services/traceurs, d'un profil documentaire et d'un manifeste de consentement. Le noyau fournit aussi un rendu accessible de consentement et des ressources différées avant choix pour les fronts Dendrila. Aucun plugin WordPress n'est nécessaire pour un site Dendrila ; le plugin `dendrila-privacy` reste la déclinaison WordPress autonome. Voir `docs/PRIVACY.md` et `docs/PRIVACY-FRONTEND.md`. La migration depuis le plugin WordPress est documentée dans `docs/PRIVACY-IMPORT-WORDPRESS.md`.

Le contrat P0 de départ, ses interfaces logiques et les limites de compatibilité MMW v1 sont décrits dans `docs/P0-CORE-CONTRACT.md`.

Le socle de référence est PHP 8.5+ / PDO ; les nouvelles installations web utilisent SQLite. Le mode historique MariaDB est conservé pour les sites existants. Le socle est documenté dans `docs/ARCHITECTURE.md`. L'implémentation cœur commence dans `src/`; elle ne remplace pas les échanges d'authentification du protocole MMW.

## Prototype local du CMS Core et première API

Parcours historique en ligne de commande : PHP 8.5+ avec `pdo_mysql` et `mbstring`, Composer et une base MariaDB dédiée. Pour une installation web neuve : `pdo_sqlite`, sans serveur SQL.

```sh
composer install
composer lint
composer test
php bin/migrate.php
php bin/bootstrap-site.php <site_id> <nom_du_site> <actor_id_proprietaire> [review_before_publish=true|false]
php bin/compile-design-style.php quiet-elegant
php bin/resolve-site-presentation.php examples/site-composition.json /chemin/vers/dendrila-design-kits/catalog.json
php bin/build-reference-site.php /chemin/vers/dendrila-design-kits/catalog.json
```

Les commandes de migration et de création de site attendent `DB_DSN`, `DB_USERNAME` et `DB_PASSWORD` dans l'environnement. Le fichier `.env.example` montre la forme attendue, mais le projet ne charge volontairement pas `.env` automatiquement. Les fichiers média doivent rester hors du webroot.

La couche HTTP expose GET /v1/config et GET /v1/snapshot, POST /v1/changes, ainsi que les routes POST /v1/auth/start, /v1/auth/verify et /v1/auth/pair du contrat MMW v1. Toutes exigent X-Lepotager-Protocol: 1. Les routes privées exigent aussi un jeton appareil dans X-Lepotager-Device-Token. Les mutations `update_fields` et les opérations `create_item`, `update_item`, `delete_item` de galerie sont raccordées aux contenus et aux permissions du CMS ; `item_action` nécessite un connecteur métier propre au site. Les routes d'authentification sont présentes, mais renvoient 503 tant qu'un adaptateur `IdentityProvider` propre au site n'est pas injecté. Le CMS ne crée pas un second système de mots de passe : l'adaptateur doit valider les identifiants, TOTP et codes d'appairage auprès du fournisseur d'identité du site. `PdoDeviceTokenIssuer` enregistre ensuite le jeton sous forme de hash après vérification de l'appartenance au site. Les jetons de développement peuvent être émis avec php bin/issue-device-token.php <site_id> <actor_id> <device_name> après la migration 002 ; cette commande ne constitue pas un parcours de production.

La galerie statique de démonstration des six directions visuelles se trouve dans `examples/design-gallery/`. Elle utilise le même contenu pour éviter de confondre style graphique et secteur métier. Le compilateur CLI transforme un preset `design-styles/*/style.json` en variables CSS bornées : aucun CSS arbitraire n'est accepté depuis la configuration. Le resolver de présentation peut ensuite associer ce preset à un design kit installé depuis `dendrila-design-kits`, vérifier son contrat et appliquer uniquement des overrides de marque bornés. `bin/build-reference-site.php` va plus loin : il assemble le contenu générique, la composition, le renderer public et le design kit installé dans `build/reference-site/`, sans MariaDB ni site réel.

Par défaut, les réglages d'API d'un site commencent avec une liste de modules vide. Une fois un mapping de module renseigné en base, le snapshot projette les contenus par l'intermédiaire des services et permissions du CMS ; il ne renvoie que les champs explicitement déclarés. La configuration des modules n'a pas encore d'écran d'administration, et le manifeste de découverte n'est pas publié.

## Principes

- Pas de code spécifique client dans MMW.
- Pas de téléchargement de code exécutable dans l'application.
- Le site public reste libre de sa technologie.
- Le serveur reste l'autorité sur les données et permissions.
- Toute nouvelle primitive doit être générique et réutilisable.
- Les outils tiers passent par des connecteurs côté serveur.
- Les kits fonctionnels et les styles visuels restent indépendants.
- La vie privée est un socle du CMS, pas une extension à installer après coup.
- Export et réversibilité doivent rester possibles.
- Accessibilité et sobriété sont des contraintes de base, pas des options.

## Administration web commune (première version)

Le moteur fournit maintenant un **back-office responsive réutilisable** dans
`src/BackOffice/`, avec ses ressources dans `public/backoffice-assets/`.
Les pages et menus passent par les services/permissions Dendrila existants ;
les médias, comptes et second facteur nécessitent les adaptateurs du site.
L'usage et la migration depuis BMH / Oscura sont détaillés dans
[`docs/BACKOFFICE-COMMUN.md`](docs/BACKOFFICE-COMMUN.md).
Le module n'est pas activé automatiquement en production.



## Médiathèque native

Images privées à l’origine, dérivés WebP, upload MMW, recherche et suppression protégée : [mise en service et contrat](docs/MEDIA-LIBRARY.md).
